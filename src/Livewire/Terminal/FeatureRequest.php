<?php

namespace Platform\Core\Livewire\Terminal;

use Livewire\Component;
use Platform\Core\Livewire\Terminal\Concerns\WithTerminalContext;

/**
 * Terminal tab that lets a user file a feature request against the dev package
 * of the module they are currently in. Talks to the dev module in-process via
 * DevFeatureRequestService, guarded so core degrades gracefully if the dev
 * module is not installed.
 *
 * Coupling stays loose: the only contract with dev is the module key string
 * (which core already tracks in the session) passed through a guarded service
 * call — no compile-time reference to dev classes.
 */
class FeatureRequest extends Component
{
    use WithTerminalContext;

    private const SERVICE = \Platform\Dev\Services\DevFeatureRequestService::class;

    /** Art des Wunsches — steuert Label am DevIssue und die Tonalität im Panel. */
    public const TYPES = [
        'bug' => 'Bug',
        'change' => 'Änderung',
        'ui' => 'UI',
        'idea' => 'Idee',
    ];

    public string $type = 'change';
    public string $title = '';
    public string $description = '';
    public string $priority = 'normal';

    /** Explizite Seiten-Identität — client-seitig gesetzt, greift auch ohne Datensatz-Kontext. */
    public string $pagePath = '';
    public string $pageTitle = '';
    public ?int $packageId = null;
    public bool $attachContext = true;

    /** @var array<int, array{id:int,name:string}> */
    public array $packageOptions = [];
    public bool $autoResolved = false;
    public bool $needsMapping = false;
    public ?string $moduleKey = null;
    public bool $devAvailable = true;

    /** Rücklauf: die letzten Wünsche des Packages mit Status. @var array<int, array<string, mixed>> */
    public array $recent = [];
    /** Formular eingeklappt lassen, solange es Verlauf gibt — Liste ist die Startansicht. */
    public bool $composing = false;

    /** Im Feature-Modus per Hover markierte Seitenbereiche. @var array<int, array{selector:string,label:string,text:string}> */
    public array $markers = [];
    /** Global in der Shell gerendert (Feature-Modus) statt als Kontext-Panel-Reiter. */
    public bool $floating = false;

    public function mount(bool $floating = false): void
    {
        $this->floating = $floating;
        $this->devAvailable = class_exists(self::SERVICE);

        // Global (Feature-Modus) ohne Panel-Props: aktuellen Seitenkontext übernehmen,
        // damit der Wunsch den Datensatz trotzdem mitführt.
        if ($this->contextType === null) {
            $payload = app(\Platform\Core\Support\PageContextState::class)->payload;
            if (!empty($payload['model']) && !empty($payload['modelId'])) {
                $this->contextType = $payload['model'];
                $this->contextId = (int) $payload['modelId'];
                $this->contextSubject = $payload['subject'] ?? null;
                $this->contextUrl = $payload['url'] ?? null;
                $this->contextSource = $payload['source'] ?? null;
            }
        }

        if ($this->devAvailable) {
            $this->loadPackages();
        }
    }

    /** Vom Overlay: einen markierten Seitenbereich aufnehmen (Feature-Modus). */
    #[\Livewire\Attributes\On('feature-marker')]
    public function addMarker(array $marker = []): void
    {
        $selector = trim((string) ($marker['selector'] ?? ''));
        if ($selector === '') {
            return;
        }

        $this->markers[] = [
            'markId' => \Illuminate\Support\Str::limit((string) ($marker['markId'] ?? ''), 40, ''),
            'selector' => \Illuminate\Support\Str::limit($selector, 300, ''),
            'label' => \Illuminate\Support\Str::limit((string) ($marker['label'] ?? $selector), 80, ''),
            'path' => \Illuminate\Support\Str::limit((string) ($marker['path'] ?? ''), 160, ''),
            'text' => \Illuminate\Support\Str::limit((string) ($marker['text'] ?? ''), 160, ''),
        ];
        $this->composing = true;
    }

    public function removeMarker(int $index): void
    {
        $markId = $this->markers[$index]['markId'] ?? null;
        unset($this->markers[$index]);
        $this->markers = array_values($this->markers);

        // Umrahmung des Elements auf der Seite wieder entfernen
        if ($markId) {
            $this->dispatch('feature-unmark', id: $markId);
        }
    }

    protected function loadPackages(): void
    {
        $teamId = $this->teamId();
        if (!$teamId) {
            return;
        }

        $this->moduleKey = session('current_module_key');
        $service = app(self::SERVICE);

        $this->packageOptions = $service->packagesForTeam($teamId)
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])
            ->values()
            ->all();

        $matched = $service->resolveForModule($teamId, $this->moduleKey);

        if ($matched) {
            $this->packageId = $matched->id;
            $this->autoResolved = true;
        } elseif ($this->moduleKey) {
            // Module is known but not mapped yet — ask once, then remember.
            $this->needsMapping = true;
        } elseif (count($this->packageOptions) === 1) {
            $this->packageId = $this->packageOptions[0]['id'];
        }

        $this->loadRecent();
    }

    /** Verlauf des aktuellen Packages laden; leer → direkt ins Formular. */
    protected function loadRecent(): void
    {
        $this->recent = [];

        if (!$this->devAvailable || !$this->packageId) {
            $this->composing = true;

            return;
        }

        $service = app(self::SERVICE);
        $package = $service->packagesForTeam($this->teamId())->firstWhere('id', $this->packageId);
        $this->recent = $package ? $service->recentForPackage($package) : [];

        // Ohne Verlauf gleich das Formular zeigen — sonst ist der Reiter leer.
        $this->composing = $this->recent === [];
    }

    public function startComposing(): void
    {
        $this->composing = true;
    }

    public function cancelComposing(): void
    {
        $this->composing = false;
        $this->reset(['title', 'description']);
        $this->priority = 'normal';
    }

    /**
     * Pick a package for the current module and persist the mapping so it
     * resolves automatically next time.
     */
    public function chooseAndMap(int $packageId): void
    {
        $this->packageId = $packageId;
        $this->needsMapping = false;
        $this->autoResolved = true;

        if (!$this->devAvailable || !$this->moduleKey) {
            return;
        }

        $teamId = $this->teamId();
        $service = app(self::SERVICE);
        $package = $service->packagesForTeam($teamId)->firstWhere('id', $packageId);

        if ($package) {
            $service->mapModule($package, $this->moduleKey);
            $this->loadRecent();
            $this->dispatch('notify', [
                'type' => 'success',
                'message' => "Modul „{$this->moduleKey}“ → {$package->name} gemerkt.",
            ]);
        }
    }

    public function changePackage(): void
    {
        $this->autoResolved = false;
        $this->packageId = null;
        // If we know the module, re-run the (remembered) mapping step.
        $this->needsMapping = (bool) $this->moduleKey;
    }

    public function submit(): void
    {
        if (!$this->devAvailable) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Dev-Modul ist nicht verfügbar.']);
            return;
        }

        $this->validate([
            'type' => 'required|in:' . implode(',', array_keys(self::TYPES)),
            'title' => 'required|string|max:300',
            'description' => 'nullable|string|max:10000',
            'priority' => 'required|in:low,normal,high',
            'packageId' => 'required|integer',
        ], [], [
            'title' => 'Titel',
            'packageId' => 'Package',
        ]);

        $teamId = $this->teamId();
        $service = app(self::SERVICE);
        $package = $service->packagesForTeam($teamId)->firstWhere('id', $this->packageId);

        if (!$package) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Package nicht gefunden.']);
            return;
        }

        $extra = [];
        $url = null;

        // Explizite Seite — welcher Bildschirm ist gemeint (auch ohne Datensatz)
        if ($this->pageTitle !== '') {
            $extra['page_title'] = $this->pageTitle;
        }
        if ($this->pagePath !== '') {
            $extra['page_path'] = $this->pagePath;
            $url = $url ?? $this->pagePath;
        }

        if ($this->attachContext && $this->hasContext()) {
            $url = $this->contextUrl ?? $url;
            $extra['context_type'] = $this->contextType;
            $extra['context_id'] = $this->contextId;
            if ($this->contextSubject) {
                $extra['context_subject'] = $this->contextSubject;
            }
            if ($this->contextSource) {
                $extra['context_source'] = $this->contextSource;
            }
        }

        // Markierte Bereiche — genau die Stellen auf der Seite, die gemeint sind.
        // Pfad + Rolle + sichtbarer Text + Selektor machen die Stelle für den Entwickler auffindbar.
        if ($this->markers !== []) {
            $extra['regions'] = array_map(
                fn ($m) => trim(
                    ($m['path'] ? $m['path'] . ' › ' : '')
                    . $m['label']
                    . ($m['text'] ? ' — „' . $m['text'] . '"' : '')
                    . ' [' . $m['selector'] . ']'
                ),
                $this->markers,
            );
        }

        $service->create($package, [
            'title' => $this->title,
            'description' => $this->description,
            'priority' => $this->priority,
            'created_by_user_id' => auth()->id(),
            'submitted_by' => auth()->user()?->name,
            'labels' => array_values(array_filter([$this->type, $this->moduleKey])),
            'url' => $url,
            'extra' => $extra,
        ]);

        $this->reset(['title', 'description', 'markers']);
        $this->priority = 'normal';

        // Rücklauf auffrischen und zurück in die Liste — der neue Wunsch steht sofort oben.
        $this->loadRecent();
        $this->composing = false;

        // Overlay-Marker im Client leeren und Feature-Modus schließen
        $this->dispatch('feature-sent');
        $this->dispatch('notify', ['type' => 'success', 'message' => self::TYPES[$this->type] . ' gesendet.']);
    }

    public function render()
    {
        return view('platform::livewire.terminal.feature-request');
    }
}
