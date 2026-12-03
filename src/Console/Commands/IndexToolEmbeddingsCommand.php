<?php

namespace Platform\Core\Console\Commands;

use Illuminate\Console\Command;
use Platform\Core\Services\ToolEmbeddingIndexer;
use Throwable;

/**
 * Indiziert alle Tools als Embeddings für die semantische Tool-Suche.
 *
 * Läuft zeitgesteuert (CoreServiceProvider-Schedule, stündlich). Dank
 * Skip-if-unchanged ist jeder Lauf nach dem ersten ein Fast-No-op.
 */
class IndexToolEmbeddingsCommand extends Command
{
    protected $signature = 'tools:embeddings:index';

    protected $description = 'Indiziert alle registrierten Tools als Embeddings (semantische Tool-Suche). Idempotent: Skip-if-unchanged.';

    public function handle(ToolEmbeddingIndexer $indexer): int
    {
        try {
            $stats = $indexer->reindex();
        } catch (Throwable $e) {
            // Kein Provider/API-Key, Netzfehler o. ä.: sauber melden, den Scheduler
            // nicht mit Stacktraces fluten. Die Suche fällt live ohnehin auf Lexik zurück.
            $this->warn('Tool-Embedding-Index übersprungen: ' . $e->getMessage());

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Tool-Embeddings: %d Tools (indiziert/geprüft: %d, übersprungen >64 Zeichen: %d).',
            $stats['total'],
            $stats['prepared'],
            $stats['skipped_oversized'],
        ));

        return self::SUCCESS;
    }
}
