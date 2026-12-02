<?php

namespace Platform\Core\Tests\Unit\Tools;

use Mockery;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Services\ToolInsightsService;
use Platform\Core\Services\ToolPermissionService;
use Platform\Core\Services\ToolRegistryService;
use Platform\Core\Tests\TestCase;
use Platform\Core\Tools\ToolRegistry;

/**
 * Golden-Set für die Tool-Suche (Slice 0 der MCP-Core-Verbesserungen).
 *
 * Zweck: ein stabiles Mess-Instrument für `tool_registry.SEARCH`. Jede Zeile ist
 * „typische Anfrage → erwarteter Top-Treffer". Läuft bei jedem Deploy mit und
 * schützt die Such-Qualität vor Regressionen.
 *
 * Bewusst über ein *deterministisches Fixture* statt über die ~1.380 echten Tools:
 * so ist das Ranking reproduzierbar und nicht davon abhängig, welche Module gerade
 * installiert sind. Das Fixture spiegelt reale Tool-Formen (Namespace.Entity.VERB,
 * zweisprachige Beschreibungen).
 *
 * Hier ankert Slice 1: wenn der Matcher Namespace-Gewicht (Kern > integrations.*)
 * und ein Synonym-/Verb-Lexikon bekommt, werden die mit "SLICE 1" markierten Fälle
 * (unten, heute noch nicht asserted) scharf geschaltet.
 */
class ToolSearchGoldenTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Baut ein minimales Fake-Tool (name + description genügen fürs Scoring).
     */
    private function tool(string $name, string $description): ToolContract
    {
        return new class($name, $description) implements ToolContract {
            public function __construct(private string $n, private string $d) {}
            public function getName(): string { return $this->n; }
            public function getDescription(): string { return $this->d; }
            public function getSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(array $arguments, ToolContext $context): ToolResult { return ToolResult::success([]); }
        };
    }

    /**
     * Repräsentatives Fixture, einmal für alle Golden-Fälle.
     *
     * @return array<ToolContract>
     */
    private function fixtureTools(): array
    {
        return [
            $this->tool('planner.projects.GET', 'Projekte auflisten (list projects).'),
            $this->tool('planner.projects.POST', 'Projekt anlegen (create a new project).'),
            $this->tool('planner.tasks.GET', 'Aufgaben auflisten (list tasks).'),
            $this->tool('helpdesk.tickets.GET', 'Support-Tickets auflisten (list tickets).'),
            $this->tool('crm.contacts.GET', 'Kontakte auflisten (list contacts).'),
            $this->tool('integrations.slack.POST', 'Nachricht an Slack senden (send a slack message).'),
        ];
    }

    private function search(string $query, int $limit = 5): array
    {
        $registry = new ToolRegistry();
        foreach ($this->fixtureTools() as $tool) {
            $registry->register($tool);
        }

        $permission = Mockery::mock(ToolPermissionService::class);
        $permission->shouldReceive('hasAccess')->andReturn(true);

        $insights = Mockery::mock(ToolInsightsService::class);

        $service = new ToolRegistryService($registry, $permission, $insights);

        return $service->search($query, [], $limit);
    }

    /**
     * Golden-Fälle, die der aktuelle (rein lexikalische) Scorer bereits erfüllt.
     *
     * @return array<string, array{0:string,1:string}>
     */
    public static function goldenCases(): array
    {
        return [
            'projects → planner.projects.GET' => ['projects', 'planner.projects.GET'],
            'tickets → helpdesk.tickets.GET'  => ['tickets', 'helpdesk.tickets.GET'],
            'contacts → crm.contacts.GET'     => ['contacts', 'crm.contacts.GET'],
            'slack → integrations.slack.POST' => ['slack', 'integrations.slack.POST'],
            'create project → planner.projects.POST' => ['create project', 'planner.projects.POST'],
        ];
    }

    /**
     * @dataProvider goldenCases
     */
    public function test_search_returns_expected_top_hit(string $query, string $expectedTopName): void
    {
        $results = $this->search($query);

        $this->assertNotEmpty($results, "Suche nach '{$query}' lieferte keinen Treffer.");
        $this->assertSame(
            $expectedTopName,
            $results[0]['name'],
            "Top-Treffer für '{$query}' war '{$results[0]['name']}', erwartet '{$expectedTopName}'."
        );
    }

    public function test_empty_query_returns_results_unranked(): void
    {
        // Leere Query: alle (erlaubten) Tools, Reihenfolge nach Name (score 0).
        $results = $this->search('');

        $this->assertNotEmpty($results);
        $this->assertCount(5, $results); // limit default
    }

    /**
     * SLICE 1 — Ziel-Fälle, die der heutige Scorer NOCH NICHT kann.
     * Hier NICHT asserted (der Test bleibt grün). In Slice 1 wandern sie nach
     * goldenCases(), sobald Namespace-Gewicht + Synonym-/Verb-Lexikon stehen:
     *
     *   'aufgabe anlegen' → planner.tasks.POST   (Synonym: Aufgabe→task, anlegen→POST)
     *   'nachricht'       → (Kern vor integrations.* — Namespace-Gewicht)
     *   'kunde'           → crm.contacts.GET      (Synonym: Kunde→contact)
     *
     * Dieser Kommentar ist bewusst Teil des Golden-Sets: er hält fest, woran
     * Slice 1 gemessen wird.
     */
    public function test_slice1_targets_are_documented(): void
    {
        $this->assertTrue(true); // Platzhalter; Ziel-Fälle siehe Doc-Block oben.
    }
}
