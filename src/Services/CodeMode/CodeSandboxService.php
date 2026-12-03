<?php

namespace Platform\Core\Services\CodeMode;

use Platform\Core\Contracts\ToolContext;
use Platform\Core\Mcp\Tools\ExecuteToolContract;
use Platform\Core\Models\CodeRun;
use Platform\Core\Tools\ToolRegistry;
use Platform\Core\Services\ToolRegistryService;
use Illuminate\Support\Facades\Log;

/**
 * Orchestriert einen Code-Mode-Lauf (Slice 6, #8).
 *
 * Baut die {@see CodeBridge} an den lebenden {@see ToolContext}, ruft die austauschbare
 * {@see CodeRuntimeInterface}, schreibt den Audit ({@see CodeRun}, fail-safe) und setzt
 * die strukturierte Antwort-Hülle zusammen. Kennt die konkrete Runtime nicht — nur das
 * Interface; der Austausch Stub → Extism ist ein Binding im CoreServiceProvider.
 */
class CodeSandboxService
{
    /** Obergrenze für die im Audit gespeicherte Ergebnis-Vorschau (Zeichen). */
    private const PREVIEW_MAX_CHARS = 4000;

    public function __construct(
        private readonly CodeRuntimeInterface $runtime,
    ) {
    }

    /**
     * Führt ein Script aus und liefert die Antwort-Hülle.
     *
     * @return array{ok:bool, result?:mixed, logs?:array, calls?:array, plans?:array, stats?:array, error?:array{code:string,message:string}}
     */
    public function run(string $source, ToolContext $context, ?int $timeoutMs = null): array
    {
        $limits = CodeLimits::fromRequest($timeoutMs);
        $bridge = new CodeBridge(
            $context,
            $limits,
            new ExecuteToolContract(),
            app(ToolRegistry::class),
            app(ToolRegistryService::class),
        );

        $run = $this->openAudit($source, $context);

        try {
            $result = $this->runtime->execute($source, $bridge, $limits);

            $stats = [
                'duration_ms' => $result->durationMs,
                'fuel_used' => $result->fuelUsed,
                'calls' => $bridge->callCount(),
            ];

            $this->closeAudit($run, 'ok', $bridge, $stats, $result->returnValue, null);

            return [
                'ok' => true,
                'result' => $result->returnValue,
                'logs' => $result->logs,
                'calls' => $bridge->recordedCalls(),
                'plans' => $bridge->recordedPlans(),
                'stats' => $stats,
            ];
        } catch (CodeRuntimeUnavailable $e) {
            $this->closeAudit($run, 'unavailable', $bridge, null, null, $e->getMessage());

            return $this->error('CODE_MODE_RUNTIME_UNAVAILABLE', $e->getMessage(), $bridge);
        } catch (CodeBridgeException $e) {
            $this->closeAudit($run, 'error', $bridge, null, null, $e->getMessage());

            return $this->error('CODE_BUDGET_EXCEEDED', $e->getMessage(), $bridge);
        } catch (\Throwable $e) {
            $this->closeAudit($run, 'error', $bridge, null, null, $e->getMessage());

            return $this->error('CODE_RUNTIME_ERROR', 'Fehler im Sandbox-Lauf: ' . $e->getMessage(), $bridge);
        }
    }

    /**
     * @return array{ok:false, calls:array, plans:array, error:array{code:string,message:string}}
     */
    private function error(string $code, string $message, CodeBridge $bridge): array
    {
        return [
            'ok' => false,
            'calls' => $bridge->recordedCalls(),
            'plans' => $bridge->recordedPlans(),
            'error' => ['code' => $code, 'message' => $message],
        ];
    }

    private function openAudit(string $source, ToolContext $context): ?CodeRun
    {
        try {
            return CodeRun::create([
                'user_id' => $context->user?->getAuthIdentifier(),
                'team_id' => $context->team?->id,
                'source_hash' => hash('sha256', $source),
                'status' => 'running',
            ]);
        } catch (\Throwable $e) {
            Log::warning('[CodeMode] Audit-Start fehlgeschlagen', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function closeAudit(?CodeRun $run, string $status, CodeBridge $bridge, ?array $stats = null, mixed $returnValue = null, ?string $error = null): void
    {
        if ($run === null) {
            return;
        }

        try {
            $preview = null;
            if ($returnValue !== null) {
                $json = json_encode($returnValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $preview = ['return' => mb_substr((string) $json, 0, self::PREVIEW_MAX_CHARS)];
            }

            $run->update([
                'status' => $status,
                'calls_count' => count($bridge->recordedCalls()),
                'plans_count' => count($bridge->recordedPlans()),
                'duration_ms' => $stats['duration_ms'] ?? null,
                'fuel_used' => $stats['fuel_used'] ?? null,
                'error' => $error,
                'result_preview' => $preview,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[CodeMode] Audit-Abschluss fehlgeschlagen', ['error' => $e->getMessage()]);
        }
    }
}
