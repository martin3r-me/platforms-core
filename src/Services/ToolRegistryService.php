<?php

namespace Platform\Core\Services;

use Platform\Core\Tools\ToolRegistry;
use Illuminate\Support\Facades\Log;

class ToolRegistryService
{
    public function __construct(
        private ToolRegistry $registry,
        private ToolPermissionService $permissionService,
        private ToolInsightsService $insightsService,
    ) {}

    /**
     * Suche nach Tools mit Multi-Wort-Tokenisierung und lexikalischem Scoring.
     *
     * @param string $query Natürlichsprachliche Suchanfrage
     * @param array  $filters {namespace?, tier?, cost_class?, kind?, deprecated?, name_glob?}
     * @param int    $limit Max Ergebnisse
     * @return array Token-sparendes Response-Format
     */
    public function search(string $query = '', array $filters = [], int $limit = 5): array
    {
        $index = $this->registry->getIndex();

        // Filter anwenden
        $index = $this->applyFilters($index, $filters);

        // Permission-Filter
        $index = array_filter($index, fn(array $meta) => $this->permissionService->hasAccess($meta['name']));

        // Scoring über den gemeinsamen Matcher (Synonyme, Kind-Bonus, Namespace-Gewicht)
        $matcher = new ToolMatcher();
        $analysis = $matcher->analyze($query);
        $tokens = $analysis['tokens'];
        $scored = [];

        foreach ($index as $name => $meta) {
            $score = $this->score($matcher, $analysis, $meta);

            // Bei leerer Query ohne Tokens: alle zeigen (score 0)
            // Bei Query mit Tokens: nur Treffer mit score > 0
            if (!empty($tokens) && $score <= 0) {
                continue;
            }

            $scored[] = ['meta' => $meta, 'score' => $score];
        }

        // Nach Score sortieren (absteigend), bei Gleichstand nach Name
        usort($scored, function ($a, $b) {
            $diff = $b['score'] <=> $a['score'];
            return $diff !== 0 ? $diff : strcmp($a['meta']['name'], $b['meta']['name']);
        });

        // Limit anwenden
        $scored = array_slice($scored, 0, $limit);

        return array_map(fn($item) => $this->formatCompact($item['meta']), $scored);
    }

    /**
     * Einzelnes Tool laden (volle Details).
     */
    public function get(string $name): ?array
    {
        $index = $this->registry->getIndex();

        if (!isset($index[$name])) {
            return null;
        }

        if (!$this->permissionService->hasAccess($name)) {
            return null;
        }

        $result = $this->formatFull($index[$name]);
        $result['commonly_followed_by'] = $this->insightsService->getCooccurrence($name);
        $result['examples'] = $this->insightsService->getExamples($name);

        return $result;
    }

    // --- Scoring ---

    /**
     * Scored ein Tool-Metadata-Array über den gemeinsamen Matcher.
     *
     * Feld-Gewichte (unverändert zur bisherigen Lexik):
     *   name exact +10 / contains +6, tag +8, intent +5, description +2
     * Plus (Slice 1): Kind-Bonus bei Verb-Treffer, Namespace-Malus für integrations.*.
     * Kind-/Namespace-Signale greifen nur bei vorhandenem Token-Treffer (Tie-Break,
     * nie Match-Macher).
     *
     * @param array{kind_hint?: ?string, tokens: array<string>} $analysis
     */
    private function score(ToolMatcher $matcher, array $analysis, array $meta): int
    {
        $base = $matcher->tokenScore($analysis['tokens'], [
            ['text' => $meta['name'] ?? '', 'exact' => 10, 'contains' => 6],
            ['values' => $meta['tags'] ?? [], 'contains' => 8],
            ['text' => $meta['intent'] ?? '', 'contains' => 5],
            ['text' => $meta['description'] ?? '', 'contains' => 2],
        ]);

        if ($base <= 0) {
            return 0;
        }

        $base += $matcher->kindBonus($meta['kind'] ?? null, $analysis);

        return $matcher->applyNamespacePenalty($base, $meta['namespace'] ?? null);
    }

    // --- Filters ---

    /**
     * Wendet Array-Filter auf den Index an.
     *
     * @param array<string, array> $index
     * @param array $filters
     * @return array<string, array>
     */
    private function applyFilters(array $index, array $filters): array
    {
        // name_glob: fnmatch()-basierter Filter
        if (!empty($filters['name_glob'])) {
            $glob = $filters['name_glob'];
            $index = array_filter($index, fn(array $meta) => fnmatch($glob, $meta['name'], FNM_CASEFOLD));
        }

        if (!empty($filters['namespace'])) {
            $ns = $filters['namespace'];
            $index = array_filter($index, fn(array $meta) => ($meta['namespace'] ?? '') === $ns);
        }

        if (!empty($filters['tier'])) {
            $tier = $filters['tier'];
            $index = array_filter($index, fn(array $meta) => ($meta['tier'] ?? '') === $tier);
        }

        if (!empty($filters['cost_class'])) {
            $cc = $filters['cost_class'];
            $index = array_filter($index, fn(array $meta) => ($meta['cost_class'] ?? '') === $cc);
        }

        if (!empty($filters['kind'])) {
            $kind = $filters['kind'];
            $index = array_filter($index, fn(array $meta) => ($meta['kind'] ?? '') === $kind);
        }

        // Deprecated-Filter (Standard: keine deprecaten zeigen)
        $showDeprecated = $filters['deprecated'] ?? false;
        if (!$showDeprecated) {
            $index = array_filter($index, fn(array $meta) => !($meta['deprecated'] ?? false));
        }

        return $index;
    }

    // --- Formatters ---

    /**
     * Token-sparendes Kompaktformat für Search-Results.
     */
    private function formatCompact(array $meta): array
    {
        $result = [
            'name' => $meta['name'],
            'intent' => $meta['intent'],
            'kind' => $meta['kind'],
            'tier' => $meta['tier'],
            'cost_class' => $meta['cost_class'],
            'namespace' => $meta['namespace'],
            'read_only' => $meta['read_only'],
        ];

        if (!empty($meta['required_params'])) {
            $result['required_params'] = array_map(
                fn($p) => ['name' => $p['name'] ?? '', 'type' => $p['type'] ?? 'string'],
                $meta['required_params']
            );
        }

        if (!empty($meta['tags'])) {
            $result['tags'] = $meta['tags'];
        }

        return $result;
    }

    /**
     * Volles Format für Einzel-Abfragen.
     */
    private function formatFull(array $meta): array
    {
        $result = $this->formatCompact($meta);
        $result['description'] = $meta['description'];
        $result['module'] = $meta['module'];
        $result['optional_params'] = $meta['optional_params'] ?? [];
        $result['deprecated'] = $meta['deprecated'] ?? false;
        $result['successor_name'] = $meta['successor_name'] ?? null;
        $result['cost_per_call_eur'] = $meta['cost_per_call_eur'] ?? null;

        return $result;
    }
}
