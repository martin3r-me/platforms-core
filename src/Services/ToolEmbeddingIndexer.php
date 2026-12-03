<?php

namespace Platform\Core\Services;

use Illuminate\Support\Facades\Log;
use Platform\Core\Tools\ToolRegistry;

/**
 * Indiziert alle registrierten Tools als Embeddings (semantische Tool-Suche,
 * Embedding-Sub-Slice der MCP-Core-Verbesserungen, #1).
 *
 * Hintergrund: Lexik + Synonyme (Slice 1) reichten live nicht — bei ~1.380 echten
 * Tools teilen sich mehrere Kern-Tools dieselben Tokens (project+create+POST), und
 * integrations.*-Tools tragen dieselben Tags. Embeddings bringen den semantischen
 * Recall; gemerged mit der Lexik (ToolRegistryService::search) bleibt das
 * Namespace-/Kind-Gewicht als Domänen-Präferenz erhalten.
 *
 * Tools sind GLOBAL (nicht team-scoped), der EmbeddingStore ist aber team-scoped.
 * Darum liegt der gesamte Tool-Korpus unter einer Sentinel-Team-ID (0) und einem
 * eigenen Entity-Type ('mcp_tool'); entity_id = kanonischer (dotted) Tool-Name.
 *
 * Re-Index läuft zeitgesteuert (stündlich, siehe CoreServiceProvider-Schedule) —
 * NICHT über manuelles artisan (Instances deployen per Loop, siehe Memory). Das
 * Skip-if-unchanged des EmbeddingService (source_hash) macht jeden Lauf nach dem
 * ersten zum Fast-No-op: nur Tools mit geändertem Text (neue/geänderte Tools eines
 * Deploys) lösen überhaupt einen API-Call aus.
 */
class ToolEmbeddingIndexer
{
    /** Globaler Tool-Korpus: Tools sind nicht team-gebunden. */
    public const SENTINEL_TEAM_ID = 0;

    /** Entity-Type des Tool-Korpus im Embedding-Store. */
    public const ENTITY_TYPE = 'mcp_tool';

    /** entity_id ist VARCHAR(64) — längere Namen überspringen (praktisch keine). */
    private const MAX_ENTITY_ID_LENGTH = 64;

    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly EmbeddingService $embeddings,
    ) {}

    /**
     * (Re-)Indiziert alle Tools. Idempotent dank Skip-if-unchanged.
     *
     * @return array{total:int, prepared:int, skipped_oversized:int}
     */
    public function reindex(): array
    {
        $index = $this->registry->getIndex();

        $entries = [];
        $skippedOversized = 0;

        foreach ($index as $name => $meta) {
            if (mb_strlen((string) $name) > self::MAX_ENTITY_ID_LENGTH) {
                $skippedOversized++;
                Log::warning('[ToolEmbeddingIndexer] Tool-Name > 64 Zeichen, nicht indiziert', ['name' => $name]);
                continue;
            }

            $entries[] = [
                'id' => (string) $name,
                'text' => $this->composeText($name, $meta),
                'metadata' => [
                    'namespace' => $meta['namespace'] ?? null,
                    'kind' => $meta['kind'] ?? null,
                    'read_only' => $meta['read_only'] ?? null,
                ],
            ];
        }

        // Batch mit Skip-if-unchanged: nur geänderte Texte kosten einen API-Call.
        $this->embeddings->embedAndStoreBatch(
            teamId: self::SENTINEL_TEAM_ID,
            entityType: self::ENTITY_TYPE,
            entries: $entries,
        );

        return [
            'total' => count($index),
            'prepared' => count($entries),
            'skipped_oversized' => $skippedOversized,
        ];
    }

    /**
     * Baut den Embedding-Text eines Tools: dotted Name + Intent + Beschreibung + Tags.
     *
     * Bewusst der dotted Name (trägt Namespace/Entity/Verb) plus die zweisprachigen
     * Intent/Description — so trägt der Vektor dieselbe Semantik wie die Lexik-Felder
     * im ToolMatcher.
     */
    private function composeText(string $name, array $meta): string
    {
        $parts = [
            (string) $name,
            (string) ($meta['intent'] ?? ''),
            (string) ($meta['description'] ?? ''),
        ];

        $tags = $meta['tags'] ?? [];
        if (is_array($tags) && count($tags) > 0) {
            $parts[] = 'tags: ' . implode(', ', $tags);
        }

        return trim(implode("\n", array_filter($parts, fn($p) => $p !== '')));
    }
}
