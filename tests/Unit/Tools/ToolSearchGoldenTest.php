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
 *
 * Deckungsbereich: Dieser Test misst den LEXIK-Pfad. `ToolRegistryService` wird hier
 * ohne `EmbeddingService` instanziiert (Konstruktor-Default null) → `search()` nimmt
 * den rein lexikalischen Zweig. Die semantische Hybrid-Suche (Embeddings + RRF-Merge)
 * braucht einen Live-Provider und wird darum nicht hier, sondern live geprüft.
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
            $this->tool('planner.tasks.POST', 'Aufgabe anlegen (create a new task).'),
            $this->tool('helpdesk.tickets.GET', 'Support-Tickets auflisten (list tickets).'),
            $this->tool('crm.contacts.GET', 'Kontakte auflisten (list contacts).'),
            $this->tool('integrations.slack.POST', 'Nachricht an Slack senden (send a slack message).'),
            // Konkurrent im Secondary-Namespace: darf den Kern-Planner NICHT verdrängen.
            $this->tool('integrations.easybill.project.POST', 'Projekt anlegen (create a project in easybill).'),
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
     * Golden-Fälle: typische Anfrage → erwarteter Top-Treffer.
     *
     * @return array<string, array{0:string,1:string}>
     */
    public static function goldenCases(): array
    {
        return [
            // Direkte lexikalische Treffer.
            'projects → planner.projects.GET' => ['projects', 'planner.projects.GET'],
            'tickets → helpdesk.tickets.GET'  => ['tickets', 'helpdesk.tickets.GET'],
            'contacts → crm.contacts.GET'     => ['contacts', 'crm.contacts.GET'],
            'slack → integrations.slack.POST' => ['slack', 'integrations.slack.POST'],
            'create project → planner.projects.POST' => ['create project', 'planner.projects.POST'],

            // Slice 1 — Synonym-Expansion (DE→EN) + Verb→Kind-Hinweis.
            'aufgabe anlegen → planner.tasks.POST' => ['aufgabe anlegen', 'planner.tasks.POST'],
            // Slice 1 — Namespace-Gewicht: Kern-Planner vor integrations.*.
            'projekt anlegen → planner.projects.POST' => ['projekt anlegen', 'planner.projects.POST'],
            // Slice 1 — Synonym-„Rettung": ohne Synonym träfe „kunde" gar nichts.
            'kunde → crm.contacts.GET' => ['kunde', 'crm.contacts.GET'],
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
        $this->assertCount(5, $results); // limit default (Fixture hat mehr als 5)
    }

    public function test_synonym_rescues_query_with_no_literal_match(): void
    {
        // „kunde" kommt in keinem Tool-Namen/Tag/Intent vor — ohne Synonym (→ contact)
        // bliebe die Suche leer. Beweist die Synonym-Expansion.
        $results = $this->search('kunde');

        $this->assertNotEmpty($results, 'Synonym-Expansion fehlt: "kunde" findet nichts.');
        $this->assertSame('crm.contacts.GET', $results[0]['name']);
    }

    public function test_core_namespace_wins_over_integrations_on_tie(): void
    {
        // Bei nahezu gleichem lexikalischen Treffer rankt der Kern-Planner vor
        // integrations.* — integrations.easybill.project.POST darf NICHT Top sein.
        $results = $this->search('projekt anlegen');

        $this->assertNotEmpty($results);
        $this->assertSame('planner.projects.POST', $results[0]['name']);
        $this->assertNotSame('integrations.easybill.project.POST', $results[0]['name']);
    }
}
