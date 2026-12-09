<?php

namespace Platform\Core\Livewire;

use Livewire\Component;
use Illuminate\Support\Facades\Auth;
use Platform\Core\PlatformCore;
use Livewire\Attributes\On;

class ModuleFlyout extends Component
{
    public $show = false;
    public $modules = [];
    public $groupedModules = [];
    public $currentModule;
    public bool $isAdmin = false;
    public array $pins = [];

    public const MAX_PINS = 5;

    #[On('open-module-flyout')]
    public function openFlyout()
    {
        $this->show = true;
        $this->loadModules();
    }

    public function mount()
    {
        $this->pins = array_values(array_filter(Auth::user()?->navbar_favorites ?? [], 'is_string'));
        $this->loadModules();
        $this->loadCurrentModule();
    }

    public function loadModules()
    {
        $user = Auth::user();
        if (!$user) {
            $this->modules = collect();
            return;
        }

        $baseTeam = $user->currentTeamRelation; // Basis-Team (nicht dynamisch)
        if (!$baseTeam) {
            $this->modules = collect();
            return;
        }

        // Admin-Rolle im aktuellen Team → steuert Sichtbarkeit der Admin-Gruppe
        $currentTeam = $user->currentTeam;
        $this->isAdmin = false;
        if ($currentTeam) {
            $pivot = $user->teams()->where('team_id', $currentTeam->id)->first()?->pivot;
            $this->isAdmin = $pivot && in_array($pivot->role, ['owner', 'admin']);
        }

        // Hole alle sichtbaren Module
        $modules = PlatformCore::getVisibleModules();

        // Filtere Module nach Berechtigung
        // Ein gebündelter Zugriffs-Check für alle Module (vorher 2–4 Queries je Modul)
        $accessible = array_flip(\Platform\Core\Models\Module::accessibleKeys($user, $baseTeam));
        $this->modules = collect($modules)->filter(fn ($module) => isset($accessible[$module['key']]))->sortBy(function($module) {
            return $module['title'] ?? $module['label'] ?? '';
        })->values();

        // Gruppierung aufbauen
        $groups = PlatformCore::getModuleGroups();
        $grouped = [];

        foreach ($this->modules as $module) {
            $groupKey = $module['group'] ?? 'other';
            $grouped[$groupKey][] = $module;
        }

        // Admin-Module nur für Admins zeigen (als eigene Gruppe ganz unten)
        if (!$this->isAdmin) {
            unset($grouped['admin']);
        }

        // Nach Gruppen-Order sortieren; Admin-Gruppe immer ganz unten
        uksort($grouped, function ($a, $b) use ($groups) {
            if ($a === 'admin') return 1;
            if ($b === 'admin') return -1;
            $orderA = $groups[$a]['order'] ?? 999;
            $orderB = $groups[$b]['order'] ?? 999;
            return $orderA <=> $orderB;
        });

        $this->groupedModules = collect($grouped)->map(function ($modules, $groupKey) use ($groups) {
            return [
                'label'   => $groupKey === 'admin'
                    ? ($groups['admin']['label'] ?? 'Administration')
                    : ($groups[$groupKey]['label'] ?? ucfirst($groupKey)),
                'modules' => $modules,
            ];
        })->toArray();
    }

    public function togglePin(string $key): void
    {
        $allowed = collect($this->modules)->pluck('key')->all();
        if (!in_array($key, $allowed, true)) {
            return;
        }

        if (in_array($key, $this->pins, true)) {
            $pins = array_values(array_diff($this->pins, [$key]));
        } elseif (count($this->pins) >= self::MAX_PINS) {
            return;
        } else {
            $pins = [...$this->pins, $key];
        }

        $this->savePins($pins);
    }

    public function movePin(string $key, string $direction): void
    {
        $i = array_search($key, $this->pins, true);
        if ($i === false) {
            return;
        }

        $j = $direction === 'up' ? $i - 1 : $i + 1;
        if ($j < 0 || $j >= count($this->pins)) {
            return;
        }

        $pins = $this->pins;
        [$pins[$i], $pins[$j]] = [$pins[$j], $pins[$i]];
        $this->savePins($pins);
    }

    protected function savePins(array $pins): void
    {
        $user = Auth::user();
        if (!$user) {
            return;
        }

        $pins = array_values($pins);
        $user->forceFill(['navbar_favorites' => $pins ?: null])->save();
        $this->pins = $pins;
        $this->dispatch('navbar-favorites-updated');
    }

    public function loadCurrentModule()
    {
        $currentPath = request()->segment(1);
        
        if ($currentPath === 'dashboard' || empty($currentPath)) {
            $this->currentModule = 'Dashboard';
        } else {
            $moduleModel = \Platform\Core\Models\Module::where('key', $currentPath)->first();
            if ($moduleModel) {
                $config = is_array($moduleModel->config) ? $moduleModel->config : json_decode($moduleModel->config, true);
                $this->currentModule = $config['title'] ?? ucfirst($currentPath);
            } else {
                $this->currentModule = ucfirst($currentPath);
            }
        }
    }

    public function openModal()
    {
        $this->show = false;
        $this->dispatch('open-modal-modules', tab: 'modules');
    }

    public function render()
    {
        return view('platform::livewire.module-flyout');
    }
}
