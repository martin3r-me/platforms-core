<?php

namespace Platform\Core\Services;

use Platform\Core\Tools\ToolRegistry;
use Illuminate\Support\Facades\Log;

class ToolRegistryService
{
    /** RRF-Dämpfung (Standardwert aus der Literatur; dämpft den Einfluss hinterer Ränge). */
    private const RRF_K = 60;

    /** Semantische Kandidaten je Suche (Recall-Puffer über das angefragte Limit). */
    private const SEMANTIC_CANDIDATES = 25;

    /**
     * $embeddings ist OPTIONAL: im Container (app(ToolRegistryService::class)) wird der
     * Singleton per Auto-Wiring injiziert → Hybrid-Suche. Direkt instanziiert (Tests)
     * bleibt es null → reine Lexik, unverändertes Verhalten.
     */
    public function __construct(
        private ToolRegistry $registry,
        private ToolPermissionService $permissionService,
        private ToolInsightsService $insightsService,
        private ?EmbeddingService $embeddings = null,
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

        // Permission-Filter (gilt als ACL auch für semantische Kandidaten: alles,
        // was hier rausfällt, kann unten nicht über Embeddings zurückkommen)
        $index = array_filter($index, fn(array $meta) => $this->permissionService->hasAccess($meta['name']));

        $matcher = new ToolMatcher();
        $analysis = $matcher->analyze($query);
        $tokens = $analysis['tokens'];

        // Leere Query: alle (erlaubten) Tools nach Name — unverändertes Verhalten.
        if (empty($tokens)) {
            $names = array_keys($index);
            sort($names);
            $names = array_slice($names, 0, $limit);

            return array_map(fn($n) => $this->formatCompact($index[$n]), $names);
        }

        // 1) Lexikalische Rangliste (Matcher: Synonyme, Kind-Bonus, Namespace-Gewicht).
        $lexical = [];
        foreach ($index as $name => $meta) {
            $score = $this->score($matcher, $analysis, $meta);
            if ($score > 0) {
                $lexical[$name] = $score;
            }
        }
        $lexicalRanks = $this->toRanks($this->sortByScoreThenName($lexical));

        // 2) Semantische Rangliste (Embeddings). Fail-safe: Fehler → leer → reine Lexik.
        $semanticRanks = $this->semanticRanks($query, $index);

        // Keine Semantik verfügbar (kein Provider, Tests, abgeschaltet): altes Verhalten.
        if (empty($semanticRanks)) {
            $ranked = array_slice($this->sortByScoreThenName($lexical), 0, $limit);

            return array_map(fn($n) => $this->formatCompact($index[$n]), $ranked);
        }

        // 3) Hybrid-Merge via Reciprocal Rank Fusion über die Vereinigung beider Listen.
        // So zählt ein Tool, das nur eine der beiden Suchen findet (Recall), und die
        // Lexik-Präferenzen (Namespace/Kind) bleiben über ihren Rang + Tiebreak erhalten.
        $candidates = array_unique(array_merge(array_keys($lexicalRanks), array_keys($semanticRanks)));
        $fused = [];
        foreach ($candidates as $name) {
            $fused[$name] = $this->rrf($lexicalRanks[$name] ?? null)
                + $this->rrf($semanticRanks[$name] ?? null);
        }

        $ranked = array_keys($fused);
        usort($ranked, function ($a, $b) use ($fused, $lexical) {
            $diff = $fused[$b] <=> $fused[$a];
            if ($diff !== 0) {
                return $diff;
            }
            // Tiebreak: stärkerer Lexik-Treffer zuerst (trägt Namespace-/Kind-Gewicht), dann Name.
            $lx = ($lexical[$b] ?? 0) <=> ($lexical[$a] ?? 0);

            return $lx !== 0 ? $lx : strcmp($a, $b);
        });
        $ranked = array_slice($ranked, 0, $limit);

        return array_map(fn($n) => $this->formatCompact($index[$n]), $ranked);
    }

    /**
     * Sortiert ein name→score-Array deterministisch: Score absteigend, dann Name.
     *
     * @param array<string,int> $scored
     * @return array<int,string> sortierte Namen (bester zuerst)
     */
    private function sortByScoreThenName(array $scored): array
    {
        $names = array_keys($scored);
        usort($names, function ($a, $b) use ($scored) {
            $diff = $scored[$b] <=> $scored[$a];
            return $diff !== 0 ? $diff : strcmp($a, $b);
        });

        return $names;
    }

    /**
     * Macht aus einer bereits sortierten Namensliste eine 1-basierte Rang-Map.
     *
     * @param array<int,string> $orderedNames bester zuerst
     * @return array<string,int> name → rank
     */
    private function toRanks(array $orderedNames): array
    {
        $ranks = [];
        $rank = 1;
        foreach ($orderedNames as $name) {
            $ranks[$name] = $rank++;
        }

        return $ranks;
    }

    /** Reciprocal-Rank-Fusion-Beitrag eines Rangs (null = nicht in dieser Liste). */
    private function rrf(?int $rank): float
    {
        return $rank === null ? 0.0 : 1.0 / (self::RRF_K + $rank);
    }

    /**
     * Semantische Rangliste über den EmbeddingService (Tool-Korpus unter Sentinel-Team).
     *
     * Fail-safe: ohne injizierten Service, bei abgeschalteter Suche oder bei jedem
     * Fehler (kein API-Key, Netz, Dimension) → leeres Array → Aufrufer fällt auf Lexik
     * zurück. Nur erlaubte/gefilterte Tools (im übergebenen $index) überleben.
     *
     * @param array<string,array> $index
     * @return array<string,int> name → rank
     */
    private function semanticRanks(string $query, array $index): array
    {
        if ($this->embeddings === null || ! config('core.mcp.tool_search.embeddings', true)) {
            return [];
        }

        try {
            $hits = $this->embeddings->search(
                teamId: ToolEmbeddingIndexer::SENTINEL_TEAM_ID,
                queryText: $query,
                entityTypes: [ToolEmbeddingIndexer::ENTITY_TYPE],
                limit: self::SEMANTIC_CANDIDATES,
            );
        } catch (\Throwable $e) {
            Log::warning('[ToolRegistryService] Semantische Suche fehlgeschlagen, Fallback auf Lexik', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        // Store liefert nach Score absteigend. Nur erlaubte/aktive Tools behalten.
        $ordered = [];
        foreach ($hits as $hit) {
            $name = (string) ($hit['entity_id'] ?? '');
            if ($name !== '' && isset($index[$name])) {
                $ordered[] = $name;
            }
        }

        return $this->toRanks($ordered);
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

        // output_schema (#3): nur ausgeben, wenn das Tool es deklariert hat.
        if (!empty($meta['output_schema'])) {
            $result['output_schema'] = $meta['output_schema'];
        }

        return $result;
    }
}
