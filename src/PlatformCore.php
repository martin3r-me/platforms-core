<?php

namespace Platform\Core;

use Platform\Core\Registry\ModuleRegistry;
use Platform\Core\Models\Team;
use Platform\Core\Models\Module;
use Illuminate\Contracts\Auth\Authenticatable;
use Platform\Core\Enums\TeamRole;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class PlatformCore
{
    // --- Module Registry ---

    /** Schema-Checks einmal pro Prozess statt je Modul und Request (information_schema-Queries). */
    private static ?bool $modulesTableExists = null;
    private static ?bool $modulesHasScopeType = null;

    /** Hash der zuletzt in die DB geschriebenen Modul-Config je Key (aus dem Cache, einmal pro Request gelesen). */
    private static ?array $syncedModuleHashes = null;
    private const SYNCED_MODULES_CACHE_KEY = 'platform:modules:synced';
    private const SYNCED_MODULES_TTL = 3600;

    private static bool $syncedModulesDirty = false;

    private static function syncedModuleHashes(): array
    {
        if (self::$syncedModuleHashes === null) {
            try {
                self::$syncedModuleHashes = (array) Cache::get(self::SYNCED_MODULES_CACHE_KEY, []);
            } catch (\Throwable $e) {
                self::$syncedModuleHashes = []; // kein Cache verfügbar → wie bisher immer abgleichen
            }
        }

        return self::$syncedModuleHashes;
    }

    /** Merken und einmal am Request-Ende schreiben (statt einmal je Modul). */
    private static function rememberSyncedModule(string $key, string $hash): void
    {
        self::$syncedModuleHashes[$key] = $hash;
        if (self::$syncedModulesDirty) {
            return;
        }
        self::$syncedModulesDirty = true;
        app()->terminating(function () {
            try {
                Cache::put(self::SYNCED_MODULES_CACHE_KEY, self::$syncedModuleHashes, self::SYNCED_MODULES_TTL);
            } catch (\Throwable $e) {
                // Cache nicht verfügbar — nächster Request gleicht erneut ab
            }
            self::$syncedModulesDirty = false;
        });
    }

    public static function modulesTableExists(): bool
    {
        return self::$modulesTableExists ??= Schema::hasTable('modules');
    }

    public static function registerModule(array $moduleConfig): void
    {
        if (!self::modulesTableExists()) {
            // Tabelle noch nicht migriert – Registrierung überspringen
            return;
        }

        $key = $moduleConfig['key'] ?? null;
        if (!$key) {
            throw new \InvalidArgumentException('Module key is required.');
        }

        // --- Reifegrad: zwingend deklariert, im Core angemeldet ---
        // Fehlt/ungültig → 'undeclared' + Hinweis (noch kein harter Zwang, bis
        // alle Module umgestellt sind). frozen = hartes „kein Agent fasst es an".
        $maturityRaw = is_string($moduleConfig['maturity'] ?? null) ? $moduleConfig['maturity'] : null;
        $maturity = \Platform\Core\Modules\ModuleMaturity::fromName($maturityRaw);
        if ($maturity === \Platform\Core\Modules\ModuleMaturity::Undeclared) {
            logger()->warning("Modul '{$key}' deklariert keinen gültigen Reifegrad (maturity).", ['given' => $maturityRaw]);
        }
        $moduleConfig['maturity'] = $maturity->value;
        $moduleConfig['frozen'] = (bool) ($moduleConfig['frozen'] ?? false);

        // Basis-Domain aus APP_URL
        $baseUrl = config('app.url');
        $parsed = parse_url($baseUrl);
        $scheme = $parsed['scheme'] ?? 'http';
        $host = $parsed['host'] ?? 'localhost';

        $routing = $moduleConfig['routing'] ?? [];
        $mode = $routing['mode'] ?? 'path';
        $prefix = $routing['prefix'] ?? strtolower($key);

        // Basis-URL automatisch berechnen
        $url = $mode === 'subdomain'
            ? "{$scheme}://{$key}.{$host}"
            : "{$scheme}://{$host}/{$prefix}";
        $moduleConfig['url'] = $url;

        // --- 1. Modul einmalig in die DB schreiben ---
        // Scope-Type: 'single' = team-spezifisch, 'parent' = root-scoped
        // Kann direkt im $moduleConfig oder in der Config-Datei (z.B. config('crm.scope_type')) gesetzt werden
        $scopeType = $moduleConfig['scope_type'] 
            ?? config(strtolower($key) . '.scope_type') 
            ?? 'single';
        
        if (!in_array($scopeType, ['single', 'parent'])) {
            $scopeType = 'single'; // Fallback auf single bei ungültigem Wert
        }

        // Prüfe ob scope_type Spalte existiert (Migration könnte noch nicht ausgeführt sein)
        $hasScopeTypeColumn = self::$modulesHasScopeType ??= Schema::hasColumn('modules', 'scope_type');

        $updateData = [
            'title'       => $moduleConfig['title'] ?? ucfirst($key),
            'description' => $moduleConfig['description'] ?? null,
            'url'         => $url,
            'config'      => $moduleConfig,
        ];

        // Nur scope_type hinzufügen, wenn Spalte existiert
        if ($hasScopeTypeColumn) {
            $updateData['scope_type'] = $scopeType;
        }

        // Nur schreiben, wenn sich die Config seit dem letzten Abgleich geändert hat —
        // vorher SELECT (+ ggf. UPDATE) je Modul bei jedem Request.
        $encoded = json_encode($updateData);
        $hash = $encoded !== false ? md5($encoded) : null;
        $synced = self::syncedModuleHashes();
        if ($hash === null || ($synced[$key] ?? null) !== $hash) {
            Module::updateOrCreate(
                ['key' => $key],
                $updateData
            );
            if ($hash !== null) {
                self::rememberSyncedModule($key, $hash);
            }
        }

        // Navigation-Daten sicher zusammenführen
        $navigation = $moduleConfig['navigation'] ?? [];
        if (!is_array($navigation)) {
            $navigation = [];
        }

        $routeName = $navigation['route'] ?? null;

        $moduleConfig['navigation'] = array_merge([
            'title' => $moduleConfig['title'] ?? ucfirst($key),
            'route' => $routeName, // explizit absichern
            'icon'  => $navigation['icon'] ?? null,
            'order' => $navigation['order'] ?? 999,
        ], $navigation);

        // Modul registrieren (nur in Registry, nicht DB)
        ModuleRegistry::register($moduleConfig);
    }

    public static function getModule(string $key): ?array
    {
        return ModuleRegistry::get($key);
    }

    /** Deklarierter Reifegrad eines Moduls (typisiert). Unbekannt → Undeclared. */
    public static function moduleMaturity(string $key): \Platform\Core\Modules\ModuleMaturity
    {
        return \Platform\Core\Modules\ModuleMaturity::fromName(ModuleRegistry::get($key)['maturity'] ?? null);
    }

    /** Ist das Modul hart gesperrt (kein Agent fasst es an)? */
    public static function moduleFrozen(string $key): bool
    {
        return (bool) (ModuleRegistry::get($key)['frozen'] ?? false);
    }

    public static function getModules(): array
    {
        return collect(ModuleRegistry::all())
            ->toArray();
    }

    /**
     * Definiert die verfügbaren Modul-Gruppen mit Label und Sortierung.
     */
    public static function getModuleGroups(): array
    {
        return [
            'home'        => ['label' => 'Persönlich', 'order' => 0.05],
            'clinical'    => ['label' => 'Ärztlich', 'order' => 0.1],
            'praxis_admin' => ['label' => 'Verwaltung', 'order' => 0.2],
            'catalog'     => ['label' => 'Kataloge', 'order' => 0.3],
            'planning' => ['label' => 'Projekte & Planung', 'order' => 1],
            'digital'  => ['label' => 'Sichtbarkeit', 'order' => 1.5],
            'content'  => ['label' => 'Kommunikation & Content', 'order' => 2],
            'sales'    => ['label' => 'Vertrieb & Kunden', 'order' => 3],
            'marketing' => ['label' => 'Marketing', 'order' => 3.5],
            'finance'  => ['label' => 'Finanzen & Verwaltung', 'order' => 4],
            'operations' => ['label' => 'Operations', 'order' => 4.5],
            'hr'       => ['label' => 'Personal & QM', 'order' => 5],
            'tools'    => ['label' => 'Support & Tools', 'order' => 6],
            'dev'      => ['label' => 'Entwicklung', 'order' => 6.5],
            'admin'    => ['label' => 'Administration', 'order' => 7],
            'other'    => ['label' => 'Sonstige', 'order' => 99],
        ];
    }

    public static function getVisibleModules(): array
    {
        $currentGuard = auth()->getDefaultDriver() ?? 'web';

        return collect(ModuleRegistry::all())
            ->filter(fn ($module) => ($module['guard'] ?? 'web') === $currentGuard)
            ->sortBy('navigation.order')
            ->toArray();
    }

    // --- Teams (unverändert) ---
    public static function createPersonalTeamFor(Authenticatable $user): Team
    {
        $team = Team::create([
            'user_id'       => $user->id,
            'name'          => "{$user->name}'s Team",
            'personal_team' => true,
        ]);

        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->teams()->attach($team, ['role' => TeamRole::OWNER->value]);

        return $team;
    }
}