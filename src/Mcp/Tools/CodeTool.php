<?php

namespace Platform\Core\Mcp\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Services\CodeMode\CodeSandboxService;
use Illuminate\Support\Facades\Log;

/**
 * Code Mode (#8, Slice 6): führt ein kleines JS-Script in einer In-Process-Sandbox aus.
 *
 * Statt viele einzelne `execute`-Runden durchs Modell zu schicken, schreibt der Agent
 * ein Script, das die Plattform-Tools über das globale `office`-Objekt aufruft, in JS
 * filtert/verbindet/aggregiert und nur das Endergebnis zurückgibt.
 *
 * Die Sandbox ist effektiv read-only: office.search/call lesen, office.plan plant
 * Schreibvorgänge (dry_run → approval_token). Der eigentliche Commit
 * (execute mit approval_token) passiert bewusst AUSSERHALB, zurück beim Aufrufer.
 */
class CodeTool implements ToolContract
{
    private const ALLOWED_KEYS = ['source', 'timeout_ms'];

    public function getName(): string
    {
        return 'code';
    }

    public function getDescription(): string
    {
        return 'Führt ein JS-Script in einer read-only-Sandbox aus, das die Plattform über '
            . '`office` nutzt: office.search(query), office.call(tool, args) (nur lesende Tools), '
            . 'office.plan(tool, args) (Probelauf eines Schreib-Tools → approval_token). '
            . 'Das Script endet mit `return <wert>`. Schreibvorgänge werden nur geplant, nicht '
            . 'ausgeführt — den zurückgegebenen approval_token löst du außerhalb per '
            . 'execute(tool, arguments, approval_token=…) ein. Nützlich, um mehrere Lese-Calls '
            . 'in einem Lauf zu verketten und auszuwerten.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'source' => [
                    'type' => 'string',
                    'description' => 'JavaScript-Quelltext. Nutzt `office.search/call/plan`, endet mit `return <wert>`.',
                ],
                'timeout_ms' => [
                    'type' => 'integer',
                    'description' => 'Optional. Wall-Clock-Limit in ms (Default 3000, max 10000).',
                ],
            ],
            'required' => ['source'],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        $unknown = array_diff(array_keys($arguments), self::ALLOWED_KEYS);
        if (!empty($unknown)) {
            return ToolResult::invalid(
                'Unbekannte(r) Payload-Key(s): "' . implode('", "', $unknown) . '". Erlaubt: "source", "timeout_ms".',
                'INVALID_PAYLOAD',
                field: implode(', ', $unknown),
                expected: 'nur "source", "timeout_ms"',
            );
        }

        $source = $arguments['source'] ?? null;
        if (!is_string($source) || trim($source) === '') {
            return ToolResult::invalid(
                'Parameter "source" ist erforderlich (JS-Quelltext).',
                'MISSING_PARAMETER',
                field: 'source',
                expected: 'string (JavaScript)',
                example: 'const r = office.call("planner.projects.GET", {limit: 5}); return r.data;',
            );
        }

        $timeoutMs = isset($arguments['timeout_ms']) ? (int) $arguments['timeout_ms'] : null;

        try {
            $outcome = app(CodeSandboxService::class)->run($source, $context, $timeoutMs);
        } catch (\Throwable $e) {
            Log::error('[CodeMode] Lauf fehlgeschlagen', ['error' => $e->getMessage()]);

            return ToolResult::failure('Code-Mode-Lauf fehlgeschlagen: ' . $e->getMessage(), 'CODE_RUNTIME_ERROR');
        }

        if (($outcome['ok'] ?? false) === true) {
            return ToolResult::success([
                'result' => $outcome['result'] ?? null,
                'logs' => $outcome['logs'] ?? [],
                'calls' => $outcome['calls'] ?? [],
                'plans' => $outcome['plans'] ?? [],
                'stats' => $outcome['stats'] ?? [],
            ]);
        }

        $error = $outcome['error'] ?? ['code' => 'CODE_RUNTIME_ERROR', 'message' => 'Unbekannter Fehler.'];

        return ToolResult::invalid(
            $error['message'] ?? 'Code-Mode-Lauf fehlgeschlagen.',
            $error['code'] ?? 'CODE_RUNTIME_ERROR',
            extra: [
                'calls' => $outcome['calls'] ?? [],
                'plans' => $outcome['plans'] ?? [],
            ],
        );
    }
}
