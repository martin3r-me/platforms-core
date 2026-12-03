<?php

namespace Platform\Core\Services\CodeMode;

use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Mcp\Tools\ExecuteToolContract;
use Platform\Core\Tools\ToolRegistry;
use Platform\Core\Services\ToolRegistryService;

/**
 * Die Brücke zwischen Sandbox-JS und Plattform (Slice 6, #8).
 *
 * Bewusst ein dünnes JS-Frontend über das bereits gehärtete `execute` — kein zweiter
 * Ausführungspfad. Dadurch erbt jeder Call automatisch Permission-Check,
 * read-only-Scope, Team-Kontext, team_id-Annotation, Fehlerformat und dry_run-Logik.
 *
 * Drei Methoden, an die die Runtime das globale `office`-Objekt bindet:
 *   - search(query)     → Tool-Discovery (read).
 *   - call(tool, args)  → read-only-Tool ausführen. FAIL-CLOSED: nur was der Index
 *                         POSITIV als read_only führt, läuft; alles andere wird als
 *                         WRITE_NOT_ALLOWED verweigert — ein Schreib-Tool kann hier
 *                         NIE ausgeführt werden.
 *   - plan(tool, args)  → Probelauf (dry_run) eines Schreib-Tools → liefert
 *                         approval_token. Schreibt NICHT; der Commit passiert außerhalb.
 *
 * Einzelne Tool-Fehler kommen als `['ok'=>false,'error'=>…]` zurück (abfangbar im
 * Script). Nur ein überschrittenes Call-Budget beendet den Lauf hart
 * ({@see CodeBridgeException}).
 */
class CodeBridge
{
    private int $callsCharged = 0;

    private bool $registryLoaded = false;

    /** @var array<int,array{tool:string,kind:string,ok:bool}> */
    private array $calls = [];

    /** @var array<int,array{tool:string,approval_token:string,expires_at:?string}> */
    private array $plans = [];

    public function __construct(
        private readonly ToolContext $context,
        private readonly CodeLimits $limits,
        private readonly ExecuteToolContract $execute,
        private readonly ToolRegistry $registry,
        private readonly ToolRegistryService $registryService,
    ) {
    }

    /**
     * Tool-Discovery (read). Liefert kompakte Deskriptoren inkl. output_schema (#4).
     *
     * @return array<int,array<string,mixed>>
     */
    public function search(string $query, int $limit = 5): array
    {
        $this->charge();
        $this->ensureRegistryLoaded();

        return $this->registryService->search($query, [], max(1, min($limit, 25)));
    }

    /**
     * Read-only-Tool ausführen. Fail-closed: nur positiv als read_only markierte Tools.
     *
     * @return array{ok:bool,data?:mixed,error?:array{code:?string,message:?string}}
     */
    public function call(string $tool, array $args = []): array
    {
        $this->charge();
        $this->ensureRegistryLoaded();

        $meta = $this->registry->getIndex()[$tool] ?? null;
        if ($meta === null) {
            return $this->fail('call', $tool, 'TOOL_NOT_FOUND', "Tool '{$tool}' unbekannt — nutze office.search(query).");
        }
        if (empty($meta['read_only'])) {
            return $this->fail('call', $tool, 'WRITE_NOT_ALLOWED',
                "'{$tool}' ist ein Schreib-Tool. In der Sandbox nur lesen; für Schreibvorgänge office.plan(tool, args) nutzen und das Token außerhalb einlösen.");
        }

        $result = $this->execute->execute(['tool' => $tool, 'arguments' => $args], $this->context);

        $this->calls[] = ['tool' => $tool, 'kind' => 'call', 'ok' => $result->success];

        return $this->envelope($result);
    }

    /**
     * Probelauf (dry_run) eines Schreib-Tools → Vorschau + approval_token. Schreibt nicht.
     *
     * @return array{ok:bool,data?:mixed,error?:array{code:?string,message:?string}}
     */
    public function plan(string $tool, array $args = []): array
    {
        $this->charge();

        $result = $this->execute->execute(
            ['tool' => $tool, 'arguments' => $args, 'dry_run' => true],
            $this->context
        );

        $this->calls[] = ['tool' => $tool, 'kind' => 'plan', 'ok' => $result->success];

        if ($result->success && is_array($result->data) && isset($result->data['approval_token'])) {
            $this->plans[] = [
                'tool' => $tool,
                'approval_token' => (string) $result->data['approval_token'],
                'expires_at' => $result->data['expires_at'] ?? null,
            ];
        }

        return $this->envelope($result);
    }

    /** @return array<int,array{tool:string,kind:string,ok:bool}> */
    public function recordedCalls(): array
    {
        return $this->calls;
    }

    /** @return array<int,array{tool:string,approval_token:string,expires_at:?string}> */
    public function recordedPlans(): array
    {
        return $this->plans;
    }

    public function callCount(): int
    {
        return $this->callsCharged;
    }

    /**
     * Zählt einen Zugriff gegen das Budget; harter Abbruch bei Überschreitung.
     */
    /**
     * Stellt (einmal pro Lauf) sicher, dass die Tool-Registry befüllt ist — sonst sähe
     * die Sandbox bei kaltem Registry-Singleton keine Tools. Nutzt denselben Load-Guard
     * wie der normale execute-Pfad.
     */
    private function ensureRegistryLoaded(): void
    {
        if (!$this->registryLoaded) {
            $this->execute->ensureLoaded();
            $this->registryLoaded = true;
        }
    }

    private function charge(): void
    {
        $this->callsCharged++;
        if ($this->callsCharged > $this->limits->maxCalls) {
            throw new CodeBridgeException(
                "Call-Budget überschritten (max {$this->limits->maxCalls} Zugriffe pro Lauf)."
            );
        }
    }

    /**
     * @return array{ok:bool,data?:mixed,error?:array{code:?string,message:?string}}
     */
    private function envelope(ToolResult $result): array
    {
        if ($result->success) {
            return ['ok' => true, 'data' => $result->data];
        }

        return [
            'ok' => false,
            'error' => ['code' => $result->errorCode, 'message' => $result->error],
        ];
    }

    /**
     * @return array{ok:false,error:array{code:string,message:string}}
     */
    private function fail(string $kind, string $tool, string $code, string $message): array
    {
        $this->calls[] = ['tool' => $tool, 'kind' => $kind, 'ok' => false];

        return ['ok' => false, 'error' => ['code' => $code, 'message' => $message]];
    }
}
