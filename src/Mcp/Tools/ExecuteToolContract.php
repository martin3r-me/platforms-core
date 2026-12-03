<?php

namespace Platform\Core\Mcp\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Events\ToolExecuted;
use Platform\Core\Events\ToolFailed;
use Platform\Core\Tools\ToolRegistry;
use Platform\Core\Tools\ToolMetadataResolver;
use Platform\Core\Services\ToolPermissionService;
use Platform\Core\Services\ToolDryRunService;
use Platform\Core\Services\DryRunUnsupported;
use Platform\Core\Services\ToolIdempotencyService;
use Illuminate\Support\Facades\Log;

/**
 * Universelles Execute Tool
 *
 * Ermöglicht das Ausführen beliebiger Tools über ein einziges MCP-Tool.
 * Löst das Problem, dass Claude.ai keine dynamisch nachgeladenen Tools nutzen kann.
 *
 * Beispiel: execute(tool="planner.projects.GET", arguments={"limit": 10})
 */
class ExecuteToolContract implements ToolContract
{
    public function getName(): string
    {
        return 'execute';
    }

    public function getDescription(): string
    {
        return 'Führt ein beliebiges Tool aus. Nutze tools__GET(module="...") um verfügbare Tools zu sehen, ' .
            'dann execute(tool="toolname", arguments={...}) um es auszuführen. ' .
            'Beispiel: execute(tool="planner.projects.GET", arguments={"limit": 10})';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'tool' => [
                    'type' => 'string',
                    'description' => 'Name des Tools (mit Punkten). Beispiel: "planner.projects.GET", "helpdesk.tickets.POST"',
                ],
                'arguments' => [
                    'type' => 'object',
                    'description' => 'Argumente für das Tool als JSON-Objekt. Siehe Tool-Schema via tools__GET.',
                ],
                'dry_run' => [
                    'type' => 'boolean',
                    'description' => 'Optional. true = Probelauf: zeigt, was passieren würde, ohne zu schreiben, und liefert ein approval_token zurück. Nur für Schreib-Tools sinnvoll.',
                ],
                'approval_token' => [
                    'type' => 'string',
                    'description' => 'Optional. Token aus einem vorherigen dry_run; führt denselben Aufruf (gleiches tool + gleiche arguments) jetzt wirklich aus.',
                ],
            ],
            'required' => ['tool'],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            $unknownKeys = array_diff(array_keys($arguments), ['tool', 'arguments', 'dry_run', 'approval_token']);
            if (!empty($unknownKeys)) {
                $hint = in_array('params', $unknownKeys, true)
                    ? ' Meintest du "arguments" statt "params"?'
                    : '';
                return ToolResult::invalid(
                    'Unbekannte(r) Payload-Key(s): "' . implode('", "', $unknownKeys) . '". ' .
                    'Erlaubt sind nur "tool", "arguments", "dry_run" und "approval_token".' . $hint,
                    'INVALID_PAYLOAD',
                    field: implode(', ', $unknownKeys),
                    expected: 'nur "tool", "arguments", "dry_run", "approval_token"',
                    example: 'execute(tool="planner.projects.GET", arguments={"limit": 10})',
                );
            }

            $toolName = $arguments['tool'] ?? null;
            $toolArguments = $arguments['arguments'] ?? [];
            $dryRun = (bool) ($arguments['dry_run'] ?? false);
            $approvalToken = $arguments['approval_token'] ?? null;
            if (!is_string($approvalToken) || $approvalToken === '') {
                $approvalToken = null;
            }
            if ($dryRun && $approvalToken !== null) {
                return ToolResult::invalid(
                    '"dry_run" und "approval_token" schließen sich aus: erst dry_run (Probelauf), dann execute mit dem zurückgegebenen approval_token.',
                    'INVALID_PAYLOAD',
                    field: 'dry_run, approval_token',
                );
            }

            // arguments kommt als Objekt ODER (von manchen Clients) als JSON-String.
            // Objekt → direkt nutzen. Leerer String → keine Argumente. Nicht-leerer String
            // → parsen; ungültiges JSON wird NICHT mehr still zu [] verschluckt (das führte
            // dazu, dass ein Tool ohne die gemeinten Argumente lief), sondern klar abgelehnt.
            if (is_string($toolArguments)) {
                $trimmed = trim($toolArguments);
                if ($trimmed === '') {
                    $toolArguments = [];
                } else {
                    $decoded = json_decode($trimmed, true);
                    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                        return ToolResult::invalid(
                            'Parameter "arguments" muss ein JSON-Objekt sein (oder gültiges JSON als String). ' .
                            'Empfangen wurde ein nicht-parsebarer String.',
                            'INVALID_PAYLOAD',
                            field: 'arguments',
                            expected: 'object',
                            example: '{"limit": 10}',
                        );
                    }
                    $toolArguments = $decoded;
                }
            }

            if (!is_string($toolName) || trim($toolName) === '') {
                return ToolResult::invalid(
                    'Parameter "tool" ist erforderlich.',
                    'MISSING_PARAMETER',
                    field: 'tool',
                    expected: 'string (Tool-Name mit Punkten)',
                    example: 'planner.projects.GET',
                );
            }

            $toolName = trim($toolName);

            // Tool in Registry finden
            $registry = app(ToolRegistry::class);

            // Stelle sicher, dass Tools geladen sind
            if (count($registry->all()) === 0) {
                $this->loadToolsIntoRegistry($registry);
            }

            // Tool finden (mit oder ohne Punkte)
            if (!$registry->has($toolName)) {
                // Versuche mit Underscores statt Punkte
                $altName = str_replace('__', '.', $toolName);
                if ($registry->has($altName)) {
                    $toolName = $altName;
                } else {
                    $suggestions = $this->suggestSimilarTools($toolName, $registry);
                    $message = "Tool '{$toolName}' nicht gefunden.";
                    $message .= $suggestions
                        ? ' Meintest du: ' . implode(', ', $suggestions) . '?'
                        : ' Nutze tool_registry.SEARCH(query="...") um Tools zu finden.';

                    return ToolResult::invalid(
                        $message,
                        'TOOL_NOT_FOUND',
                        field: 'tool',
                        example: $suggestions[0] ?? 'planner.projects.GET',
                        extra: $suggestions ? ['suggestions' => $suggestions] : [],
                    );
                }
            }

            $tool = $registry->get($toolName);

            // Berechtigungsprüfung: Hat der User Zugriff auf das Modul?
            try {
                $permissionService = app(ToolPermissionService::class);
                if (!$permissionService->hasAccess($toolName)) {
                    return ToolResult::failure(
                        "Kein Zugriff auf Tool '{$toolName}'. Das Modul ist für dein Team nicht freigeschaltet.",
                        'ACCESS_DENIED'
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('[MCP Execute] Permission-Check fehlgeschlagen, erlaube Zugriff', [
                    'tool' => $toolName,
                    'error' => $e->getMessage(),
                ]);
            }

            // READ-ONLY-SCOPE: ein Token OHNE Schreibrecht darf nur read_only-Tools ausführen (Lese-
            // Ausweis, z.B. für den persönlichen Assistenten: sehen mit dem read-Token des Principals,
            // handeln mit dem eigenen). Bestehende Voll-Token (scope "*") + Session/TransientToken sind
            // nicht betroffen (tokenCan('*') → true). Nur echte read-scoped Token werden eingeschränkt.
            // Eingeschränkt wird NUR ein Token, der den `read`-Scope POSITIV trägt UND weder `write`
            // noch `*` (opt-in-Lese-Ausweis, z.B. per `api:token:create --scope=read`). Alles andere —
            // Voll-Token (`*`/`write`), OAuth-Connector-Token mit anderen/leeren Scopes, Session ohne
            // Token — bleibt UNANGETASTET. So blockt der Schutz nur echte Lese-Ausweise, nie legitime
            // Schreib-Clients. Ist ein solcher Lese-Token vorhanden, greift fail-CLOSED (read_only nicht
            // ermittelbar → gesperrt). Der MCP-Pfad hängt den Token via withAccessToken an.
            $user = $context->user;
            $accessToken = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
            if ($accessToken && method_exists($accessToken, 'can')
                && $accessToken->can('read') && !$accessToken->can('write') && !$accessToken->can('*')) {
                $isReadOnly = false;
                try {
                    $isReadOnly = !empty((new ToolMetadataResolver())->resolve($tool)['read_only']);
                } catch (\Throwable $e) {
                    Log::warning('[MCP Execute] read_only nicht ermittelbar → sperre für read-only-Token', [
                        'tool' => $toolName,
                        'error' => $e->getMessage(),
                    ]);
                }
                if (!$isReadOnly) {
                    return ToolResult::failure(
                        "Token ist read-only: '{$toolName}' ist ein schreibendes Tool und erfordert den 'write'-Scope.",
                        'SCOPE_DENIED'
                    );
                }
            }

            // --- dry_run / Freigabe-Token (Slice 5, #7) ---
            $meta = $registry->getIndex()[$toolName] ?? [];
            $isReadOnlyTool = !empty($meta['read_only']);

            // Echte Ausführung per Freigabe-Token: Token muss zu Tool + Argumenten + User
            // passen; wird dabei einmalig verbraucht.
            if ($approvalToken !== null) {
                $check = app(ToolDryRunService::class)->redeem($approvalToken, $toolName, $toolArguments, $context);
                if (!$check['valid']) {
                    return ToolResult::invalid(
                        'Freigabe-Token ungültig: ' . $check['reason'],
                        'APPROVAL_TOKEN_INVALID',
                        field: 'approval_token',
                    );
                }
                // gültig → echte Ausführung, mit Idempotenz-Dedup (Option A, Slice 6).
                return $this->runRealWithIdempotency($tool, $toolName, $toolArguments, $context, $registry);
            } elseif ($dryRun) {
                // Probelauf: zeigt, was passieren würde, ohne zu schreiben, und prägt ein Token.
                // Read-only-Tools haben keine Nebenwirkung → einfach real ausführen (kein Token).
                if ($isReadOnlyTool) {
                    return $this->runReal($tool, $toolName, $toolArguments, $context, $registry);
                }

                try {
                    $plan = app(ToolDryRunService::class)->preview($tool, $meta, $toolName, $toolArguments, $context);
                } catch (DryRunUnsupported $e) {
                    return ToolResult::invalid(
                        "Für '{$toolName}' ist kein Probelauf möglich — es würde real schreiben und unterstützt dry_run nicht.",
                        'DRY_RUN_UNSUPPORTED',
                        field: 'dry_run',
                    );
                }

                return ToolResult::success([
                    'dry_run' => true,
                    'mode' => $plan['mode'],
                    'preview' => $plan['preview'],
                    'approval_token' => $plan['approval_token'],
                    'expires_at' => $plan['expires_at'],
                    'note' => 'Simuliert — nichts gespeichert. Zum echten Ausführen execute(tool, arguments, approval_token=…) mit demselben tool und denselben arguments aufrufen.',
                ]);
            }

            // Echte Ausführung (normal oder per Token freigegeben).
            return $this->runReal($tool, $toolName, $toolArguments, $context, $registry);

        } catch (\Throwable $e) {
            $duration = 0;
            $memUsage = 0;

            try {
                event(new ToolFailed(
                    toolName: $toolName ?? 'unknown',
                    arguments: $toolArguments ?? [],
                    context: $context,
                    errorMessage: $e->getMessage(),
                    errorCode: 'EXECUTION_ERROR',
                    exception: $e,
                    duration: $duration,
                    memoryUsage: $memUsage,
                    traceId: $traceId ?? null,
                ));
            } catch (\Throwable $eventError) {
                // Silent
            }

            Log::error('[MCP Execute] Fehler', [
                'tool' => $toolName ?? 'unknown',
                'error' => $e->getMessage(),
            ]);
            return ToolResult::failure('Fehler: ' . $e->getMessage(), 'EXECUTION_ERROR');
        }
    }

    /**
     * Führt das Tool WIRKLICH aus (persistierend): team_id-Annotation (Slice 3),
     * Tracking-Event, Rückgabe. Gemeinsamer Pfad für normalen execute und
     * Token-freigegebene Ausführung (Slice 5).
     */
    /**
     * Echte Ausführung AUF DEM TOKEN-PFAD mit Idempotenz-Dedup (Option A, Slice 6, #7/#8).
     *
     * Bewusst eng: nur der per approval_token freigegebene Schreibweg (= der aus Code Mode)
     * erbt die content-abgeleitete Dedup des {@see ToolIdempotencyService}. Der normale
     * execute-Pfad bleibt unverändert (keine globale Verhaltensänderung quer durch alle
     * Module — siehe Grundsatzentscheidung „eng statt breit").
     *
     * Nur Tools, die sich selbst als `idempotent` deklarieren (ToolMetadataContract),
     * werden dedupliziert; bei gleichem tool+args+user+team innerhalb 24 h kommt das
     * vorige Ergebnis zurück statt eines zweiten Schreibvorgangs. Create-Tools ohne das
     * Flag bleiben best-effort (nur das Single-use-Token schützt vor Replay). Fail-safe:
     * jeder Fehler im Dedup-Pfad fällt auf normale Ausführung zurück.
     */
    private function runRealWithIdempotency(ToolContract $tool, string $toolName, array $toolArguments, ToolContext $context, ToolRegistry $registry): ToolResult
    {
        $idempotencyKey = null;

        try {
            $isIdempotent = $tool instanceof ToolMetadataContract
                && !empty($tool->getMetadata()['idempotent']);

            if ($isIdempotent) {
                $service = app(ToolIdempotencyService::class);
                $idempotencyKey = $service->generateKey($toolName, $toolArguments, $context);

                $duplicate = $service->checkDuplicate($idempotencyKey);
                if ($duplicate) {
                    Log::info('[MCP Execute] Idempotenz-Treffer — vorheriges Ergebnis', [
                        'tool' => $toolName,
                        'original_execution_id' => $duplicate->id,
                    ]);

                    return ToolResult::success(
                        $duplicate->result_data ?? [],
                        [
                            'idempotent_replay' => true,
                            'original_execution_id' => $duplicate->id,
                        ],
                    );
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[MCP Execute] Idempotenz-Check übersprungen', ['error' => $e->getMessage()]);
            $idempotencyKey = null;
        }

        return $this->runReal($tool, $toolName, $toolArguments, $context, $registry, $idempotencyKey);
    }

    private function runReal(ToolContract $tool, string $toolName, array $toolArguments, ToolContext $context, ToolRegistry $registry, ?string $idempotencyKey = null): ToolResult
    {
        Log::info('[MCP Execute] Tool wird ausgeführt', [
            'tool' => $toolName,
            'arguments' => array_keys($toolArguments),
        ]);

        $start = microtime(true);
        $memStart = memory_get_usage();
        $traceId = bin2hex(random_bytes(8));

        $result = $tool->execute($toolArguments, $context);

        // Slice 3 (#6): team_id in jede Schreibantwort — macht transparent, in welchem
        // Team der Schreibvorgang lief.
        $result = $this->annotateWriteWithTeamId($result, $toolName, $registry, $context);

        $duration = microtime(true) - $start;
        $memUsage = memory_get_usage() - $memStart;

        try {
            $trackedResult = new ToolResult(
                success: $result->success,
                data: $result->data,
                error: $result->error,
                errorCode: $result->errorCode,
                metadata: array_merge($result->metadata, [
                    'source' => 'mcp_execute',
                    'token_estimate_input' => (int) (mb_strlen(json_encode($toolArguments)) / 4),
                    'token_estimate_output' => (int) (mb_strlen(json_encode($result->data ?? [])) / 4),
                ]),
            );

            event(new ToolExecuted(
                toolName: $toolName,
                arguments: $toolArguments,
                context: $context,
                result: $trackedResult,
                duration: $duration,
                memoryUsage: $memUsage,
                traceId: $traceId,
                idempotencyKey: $idempotencyKey,
            ));
        } catch (\Throwable $e) {
            Log::warning('[MCP Execute] Event-Tracking fehlgeschlagen', ['error' => $e->getMessage()]);
        }

        return $result;
    }

    /**
     * Hängt an eine erfolgreiche SCHREIB-Antwort das betroffene team_id an (Slice 3, #6).
     *
     * Nur Schreib-Tools (nicht read_only), nur wenn data ein assoziatives Array ohne
     * bereits vorhandenes team_id ist. Lesetools, Listen/Skalare und selbst geliefertes
     * team_id bleiben unverändert.
     *
     * Rein additiv: hängt dem Antwort-Envelope ein beschreibendes team_id an, nachdem
     * der Schreibvorgang gelaufen ist — ändert KEIN Modul-Verhalten (keine Jobs, keine
     * Daten/Logik). Darum gilt das auch für recruiting/foodalchemist/hcm: die
     * Unantastbar-Regel schützt vor aktivem Eingriff, nicht vor einer additiven Hülle.
     *
     * Sitzt im execute-Pfad (nicht im Adapter), weil nur hier die Tool-Identität
     * (kind via gecachten Registry-Index) vorliegt. team_id muss in data, da der
     * MCP-Adapter nur data rendert, nicht metadata.
     */
    private function annotateWriteWithTeamId(ToolResult $result, string $toolName, ToolRegistry $registry, ToolContext $context): ToolResult
    {
        if (!$result->success) {
            return $result;
        }

        $teamId = $context->team?->id;
        if ($teamId === null) {
            return $result;
        }

        $meta = $registry->getIndex()[$toolName] ?? null;
        if ($meta === null || !empty($meta['read_only'])) {
            return $result; // nur Schreib-Tools
        }

        $data = $result->data;
        // Nur assoziative Arrays sinnvoll annotierbar; Listen/Skalare/null unangetastet.
        if (!is_array($data) || array_is_list($data) || array_key_exists('team_id', $data)) {
            return $result;
        }

        $data['team_id'] = $teamId;

        return new ToolResult(
            success: true,
            data: $data,
            error: null,
            errorCode: null,
            metadata: $result->metadata,
            images: $result->images,
        );
    }

    /**
     * Schlägt bei unbekanntem Tool-Namen ähnliche echte Namen vor (Tippfehler-Hilfe, Slice 2).
     *
     * Reine String-Ähnlichkeit (similar_text) über alle registrierten Namen — der
     * Fehlerfall ist ein vertippter/erfundener NAME, kein semantischer Freitext, darum
     * passt Namens-Ähnlichkeit besser als die semantische Suche. Es werden nur Tools
     * vorgeschlagen, auf die der User Zugriff hat (wie die Suche).
     *
     * @return array<int, string>
     */
    private function suggestSimilarTools(string $unknown, ToolRegistry $registry, int $max = 5): array
    {
        $needle = mb_strtolower(str_replace('__', '.', trim($unknown)));
        if ($needle === '') {
            return [];
        }

        $scored = [];
        foreach ($registry->names() as $name) {
            $percent = 0.0;
            similar_text($needle, mb_strtolower($name), $percent);
            if ($percent >= 45.0) {
                $scored[$name] = $percent;
            }
        }

        if (empty($scored)) {
            return [];
        }

        arsort($scored);

        $out = [];
        try {
            $permission = app(ToolPermissionService::class);
            foreach (array_keys($scored) as $name) {
                if ($permission->hasAccess($name)) {
                    $out[] = $name;
                    if (count($out) >= $max) {
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            $out = array_slice(array_keys($scored), 0, $max);
        }

        return $out;
    }

    /**
     * Stellt sicher, dass die Registry befüllt ist (idempotent). Öffentlich, damit
     * Code Mode (CodeBridge) denselben Load-Guard nutzen kann, bevor es getIndex()/
     * search() anfasst — sonst sähe es bei leerer Registry keine Tools.
     */
    public function ensureLoaded(): void
    {
        $registry = app(ToolRegistry::class);
        if (count($registry->all()) === 0) {
            $this->loadToolsIntoRegistry($registry);
        }
    }

    /**
     * Lädt Tools in die Registry
     */
    private function loadToolsIntoRegistry(ToolRegistry $registry): void
    {
        try {
            // Core-Tools laden
            $coreTools = \Platform\Core\Tools\ToolLoader::loadCoreTools();
            foreach ($coreTools as $tool) {
                if (!$registry->has($tool->getName())) {
                    $registry->register($tool);
                }
            }

            // Module-Tools laden
            $modulesPath = realpath(__DIR__ . '/../../../../modules');
            if ($modulesPath && is_dir($modulesPath)) {
                $moduleTools = \Platform\Core\Tools\ToolLoader::loadFromAllModules($modulesPath);
                foreach ($moduleTools as $tool) {
                    if (!$registry->has($tool->getName())) {
                        $registry->register($tool);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[MCP Execute] Tool-Loading fehlgeschlagen', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
