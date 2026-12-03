<?php

namespace Platform\Core\Mcp\Servers;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Contracts\Transport;
use Platform\Core\Tools\ToolRegistry;
use Platform\Core\Services\ToolPermissionService;
use Platform\Core\Mcp\McpSessionToolManager;
use Platform\Core\Mcp\Tools\ToolDiscoveryToolContract;
use Platform\Core\Mcp\Tools\ExecuteToolContract;
use Platform\Core\Mcp\Tools\CodeTool;
use Platform\Core\Mcp\Adapters\ToolContractAdapter;
use Platform\Core\Models\McpSession;
use Platform\Core\SemanticLayer\Services\SemanticLayerResolver;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Discovery-basierter MCP Server
 *
 * Implementiert das Discovery-Layer Pattern für MCP:
 * - Initial nur 5 Discovery-Tools (user, teams, context, modules, tools.GET)
 * - LLM ruft tools.GET(module="...") auf → Tools werden zur Session hinzugefügt
 * - Bei nächster tools/list Anfrage sind die neuen Tools verfügbar
 *
 * Diese Architektur ist skalierbar und überlastet nicht das Context Window.
 */
class DiscoveryMcpServer extends Server
{
    protected string $name = 'Platform MCP Server';
    protected string $version = '1.0.0';
    protected string $instructions = <<<'MARKDOWN'
Platform MCP Server. Bietet Zugriff auf alle registrierten Tools der Platform.

## Team-Kontext

Der Team-Kontext ist beim Session-Start **automatisch gesetzt** (dein aktives UI-Team bzw. das Team der MCP-Session) — alle Tools laufen von sich aus im richtigen Team, kein Erstcall nötig. `core__context__GET` ist daher **optional**: nutze es, wenn du den aktiven Kontext sehen oder bestätigen willst; mit `core__team__switch` wechselst du das Team. Schreibende Tools geben das betroffene Team als `team_id` in ihrer Antwort zurück.

## Immer verfügbare Tools

Diese Tools sind von Anfang an aufrufbar — ohne Nachladen:

- `core__context__GET` - Aktiver Team-Kontext (optional — Kontext ist automatisch gesetzt)
- `core__user__GET` - Wer bin ich? (User-Info)
- `core__teams__GET` - Welche Teams habe ich?
- `core__modules__GET` - Welche Module gibt es?
- `core__team__switch` - Team-Kontext wechseln (Session-basiert)
- `tool_registry__SEARCH` - Passende Tools finden (natürlichsprachliche Suche)
- `execute` - Ein beliebiges Tool ausführen: `execute(tool="<name>", arguments={...})`
- `tools__GET` - (optional) Alle Tools eines Moduls in die Session nachladen. Hinweis: Viele Clients übernehmen nachgeladene Tools nicht — in dem Fall stattdessen `execute` verwenden.

## Tools finden und ausführen

1. `tool_registry__SEARCH(query="...")` liefert passende Tool-Namen.
2. Details zu einem Tool (Parameter, Beispiele, häufige Folge-Tools):
   `execute(tool="tool_registry.GET", arguments={"name": "<name>"})`
3. Ausführen: `execute(tool="<name>", arguments={...})`.
   Beispiel: `execute(tool="planner.projects.GET", arguments={"limit": 10})`

Alternativ ganze Module aktivieren: `tools__GET(module="planner")` — nur sinnvoll, wenn dein Client nachgeladene Tools unterstützt; sonst führt `execute` jedes Tool direkt aus.

## Skills

Wiederverwendbare Schritt-für-Schritt-Anleitungen (Markdown mit definierten Tool-Abhängigkeiten) — erreichbar über `execute`:

- Suchen: `execute(tool="skill_registry.SEARCH", arguments={"query": "..."})`
- Laden: `execute(tool="skill_registry.GET", arguments={"code": "..."})`

MARKDOWN;

    /**
     * listChanged aktivieren für dynamisches Tool-Loading
     */
    protected array $capabilities = [
        self::CAPABILITY_TOOLS => [
            'listChanged' => true,
        ],
        self::CAPABILITY_RESOURCES => [
            'listChanged' => false,
        ],
        self::CAPABILITY_PROMPTS => [
            'listChanged' => false,
        ],
    ];

    private ?string $sessionId = null;

    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        // Session ID basierend auf User-ID (stabil über HTTP Requests)
        // Transport sessionId() ist oft null bei HTTP, daher User-basiert
        $this->sessionId = $this->resolveSessionId();
    }

    /**
     * Ermittelt eine stabile Session-ID pro Verbindung
     *
     * Priorität: Transport Session ID > User-basiert > UUID Fallback
     * Persistiert in mcp_sessions Tabelle (wenn verfügbar).
     */
    private function resolveSessionId(): string
    {
        // 1. Transport Session ID (stabil für SSE-Verbindungen)
        $transportSessionId = $this->transport->sessionId();
        $source = 'unknown';

        if ($transportSessionId) {
            $sessionId = 'mcp_' . $transportSessionId;
            $source = 'transport';
        } else {
            // 2. User-basiert (stabil über HTTP Requests)
            try {
                $user = auth()->user();
                if ($user && $user->id) {
                    $sessionId = 'mcp_user_' . $user->id;
                    $source = 'user_fallback';
                }
            } catch (\Throwable $e) {
                // Auth nicht verfügbar
            }
        }

        // 3. Fallback: UUID
        if (!isset($sessionId)) {
            $sessionId = 'mcp_' . Str::uuid()->toString();
            $source = 'uuid_fallback';
        }

        Log::info('[MCP Session] Session-ID resolved', [
            'session_id' => substr($sessionId, 0, 20) . '...',
            'source' => $source,
            'has_transport_id' => (bool) $transportSessionId,
        ]);

        // Session in DB persistieren (graceful wenn Tabelle noch nicht existiert)
        try {
            $user = $user ?? auth()->user();
            if ($user && $user->id) {
                McpSession::findOrCreateForSession($sessionId, $user->id);
            }
        } catch (\Throwable $e) {
            Log::warning('[DiscoveryMcpServer] McpSession konnte nicht erstellt werden', [
                'error' => $e->getMessage(),
            ]);
        }

        return $sessionId;
    }

    /**
     * Boot-Methode - lädt nur Discovery-Tools initial
     */
    public function boot(): void
    {
        try {
            parent::boot();
        } catch (\Throwable $e) {
            Log::error("[DiscoveryMcpServer] Fehler beim Parent-Boot", [
                'error' => $e->getMessage(),
            ]);
        }

        // Session ID wurde bereits im Constructor ermittelt

        try {
            $registry = app(ToolRegistry::class);
            $permissionService = null;
            try {
                $permissionService = app(ToolPermissionService::class);
            } catch (\Throwable $e) {
                // Permission service nicht verfügbar
            }

            // 1. Discovery-Tools laden (5 Basis-Tools)
            $discoveryTools = McpSessionToolManager::getDiscoveryTools($registry);
            $discoveryToolNames = McpSessionToolManager::getDiscoveryToolNames();

            // Configure ToolDiscoveryToolContract with static settings
            ToolDiscoveryToolContract::configure(
                $this->sessionId,
                $registry,
                $permissionService,
                function(array $newTools) {
                    $this->addToolsToSession($newTools);
                }
            );

            foreach ($discoveryTools as $tool) {
                // Alle Tools via ToolContractAdapter wrappen (inkl. tools.GET)
                if ($tool->getName() === 'tools.GET') {
                    // Create instance and wrap with adapter
                    $discoveryTool = new ToolDiscoveryToolContract();
                    $adapter = new ToolContractAdapter($discoveryTool, $this->sessionId);
                    $this->tools[] = $adapter;
                } else {
                    // Normale Discovery-Tools via Adapter
                    try {
                        $adapter = new ToolContractAdapter($tool, $this->sessionId);
                        $this->tools[] = $adapter;
                    } catch (\Throwable $e) {
                        Log::warning("[DiscoveryMcpServer] Discovery-Tool Wrapping fehlgeschlagen", [
                            'tool' => $tool->getName(),
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            // Execute-Tool hinzufügen (ermöglicht Ausführung beliebiger Tools)
            try {
                $executeTool = new ExecuteToolContract();
                $adapter = new ToolContractAdapter($executeTool, $this->sessionId);
                $this->tools[] = $adapter;
            } catch (\Throwable $e) {
                Log::warning("[DiscoveryMcpServer] Execute-Tool konnte nicht hinzugefügt werden", [
                    'error' => $e->getMessage(),
                ]);
            }

            // Code-Mode-Tool hinzufügen (#8): JS-Sandbox über office.search/call/plan
            try {
                $codeTool = new CodeTool();
                $adapter = new ToolContractAdapter($codeTool, $this->sessionId);
                $this->tools[] = $adapter;
            } catch (\Throwable $e) {
                Log::warning("[DiscoveryMcpServer] Code-Tool konnte nicht hinzugefügt werden", [
                    'error' => $e->getMessage(),
                ]);
            }

            // 2. Session-Tools laden (falls bereits Tools in der Session sind)
            $sessionTools = McpSessionToolManager::getSessionTools($this->sessionId, $registry);
            foreach ($sessionTools as $tool) {
                // Überspringe Discovery-Tools (sind bereits oben hinzugefügt)
                if (in_array($tool->getName(), $discoveryToolNames)) {
                    continue;
                }

                try {
                    $adapter = new ToolContractAdapter($tool, $this->sessionId);
                    $this->tools[] = $adapter;
                } catch (\Throwable $e) {
                    Log::warning("[DiscoveryMcpServer] Session-Tool Wrapping fehlgeschlagen", [
                        'tool' => $tool->getName(),
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $loadedCount = McpSessionToolManager::getLoadedToolCount($this->sessionId);

            Log::info('[MCP Discovery] Server boot', [
                'session_id' => substr($this->sessionId, 0, 8) . '...',
                'discovery_tools' => count($discoveryTools),
                'session_tools' => $loadedCount,
                'total_tools' => count($this->tools),
            ]);

            // Semantic Layer in instructions injizieren (graceful)
            $this->injectSemanticLayer();

        } catch (\Throwable $e) {
            Log::error("[DiscoveryMcpServer] Boot fehlgeschlagen", [
                'error' => $e->getMessage(),
                'trace' => substr($e->getTraceAsString(), 0, 500),
            ]);
        }
    }

    /**
     * Semantic Layer in $this->instructions injizieren.
     *
     * Resolves den Layer für das aktuelle Team mit Modul-Gate "mcp"
     * und hängt den rendered_block an die Server-Instructions an.
     * Graceful: Fehler führen nie zum Boot-Abbruch.
     */
    private function injectSemanticLayer(): void
    {
        try {
            $user = auth()->user();
            if (!$user) {
                return;
            }

            // Team: MCP-Session-Team > User's current UI team
            $team = null;
            try {
                $mcpSession = McpSession::find($this->sessionId);
                if ($mcpSession?->team_id) {
                    $team = $mcpSession->team;
                }
            } catch (\Throwable $e) {
                // graceful
            }
            if (!$team && method_exists($user, 'currentTeam')) {
                $team = $user->currentTeam;
            }

            $resolver = app(SemanticLayerResolver::class);
            $resolved = $resolver->resolveFor($team, 'mcp');

            if ($resolved->isEmpty()) {
                return;
            }

            $this->instructions .= "\n\n" . $resolved->rendered_block;

            Log::info('[MCP SemanticLayer] Layer injected into instructions', [
                'scope_chain' => $resolved->scope_chain,
                'version_chain' => $resolved->version_chain,
                'token_count' => $resolved->token_count,
                'team_id' => $team?->id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[MCP SemanticLayer] Injection failed (graceful skip)', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Fügt Tools zur aktuellen Session hinzu
     *
     * Wird vom McpToolDiscoveryTool aufgerufen wenn neue Tools geladen werden.
     * Die Tools werden in das $tools Array gepusht und sind dann bei der
     * nächsten tools/list Anfrage verfügbar.
     *
     * @param array<\Platform\Core\Contracts\ToolContract> $newTools
     */
    private function addToolsToSession(array $newTools): void
    {
        foreach ($newTools as $tool) {
            try {
                $adapter = new ToolContractAdapter($tool, $this->sessionId);
                $this->tools[] = $adapter;

                Log::debug("[DiscoveryMcpServer] Tool zur Session hinzugefügt", [
                    'tool' => $tool->getName(),
                ]);
            } catch (\Throwable $e) {
                Log::warning("[DiscoveryMcpServer] Tool hinzufügen fehlgeschlagen", [
                    'tool' => $tool->getName(),
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

}
