<?php

use Platform\Core\Enums\ContextDateTimeKind;

return [

    /*
    |--------------------------------------------------------------------------
    | Stale-Purge (platform:purge-stale-records)
    |--------------------------------------------------------------------------
    |
    | Default AUS. Aktiv soft-deleted der Sonntags-Job alle Records (jede Tabelle
    | mit last_viewed_at), die länger als `days` nicht angesehen wurden —
    | unabhängig von Status. Nur bewusst einschalten.
    |
    */

    'purge_stale_records' => [
        'enabled' => (bool) env('CORE_PURGE_STALE_RECORDS', false),
        'days' => (int) env('CORE_PURGE_STALE_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Context-Date-Times: Dual-Write-Whitelist
    |--------------------------------------------------------------------------
    |
    | Zentrale Whitelist der Models, deren Datums-Spalten in die generische
    | core_context_date_times-Tabelle gespiegelt werden (Dual-Write). Der
    | Schlüssel ist die Model-Klasse (FQCN – muss NICHT installiert sein, der
    | Eintrag wird zur Laufzeit per class_exists() geguarded). Der Wert ist ein
    | Map "Spalte => Konfiguration":
    |
    |   'due_date' => ['kind' => ContextDateTimeKind::Due, 'label' => 'Fällig'],
    |
    | Erlaubte Kurzform, wenn kein Label nötig ist:
    |
    |   'due_date' => ContextDateTimeKind::Due,
    |
    | Wer schreibt?
    |   - Models, die das Trait Platform\Core\Traits\HasContextDateTimes nutzen,
    |     registrieren den Observer selbst (bootHasContextDateTimes()).
    |   - Für Models OHNE das Trait (z.B. weil das Modul-Package noch nicht
    |     angepasst wurde) registriert der CoreServiceProvider den Observer
    |     automatisch anhand dieser Whitelist. So funktioniert der Dual-Write
    |     auch ohne Änderung am Fremd-Package.
    |
    | Das `source`-Feld der erzeugten Row lautet stets
    | "migrated_from:<table>.<column>" und dient als idempotenter Identity-Key
    | für Re-Runs des Backfills.
    |
    */

    'context_date_times' => [

        'sync' => [

            \Platform\Planner\Models\PlannerTask::class => [
                'due_date' => ['kind' => ContextDateTimeKind::Due, 'label' => 'Fällig'],
            ],

            // OKR-Zyklen (Klasse heißt Cycle, NICHT OkrCycle). Achtung: okr_cycles hat
            // KEINE Spalten starts_at/ends_at – das sind Accessor-Attribute auf dem Model
            // (getStartsAtAttribute/getEndsAtAttribute), die an das verknüpfte
            // CycleTemplate (okr_cycle_templates.starts_at/ends_at, date) delegieren.
            // getAttribute() löst diese Accessoren auf, daher greift der Dual-Write
            // trotzdem; context bleibt der Cycle (per-Zyklus-Band in der Timeline),
            // team_id kommt aus okr_cycles.team_id. Ändert sich später das Template selbst,
            // wird der Mirror erst beim nächsten Cycle-Save aktualisiert (Cycle-Save feuert
            // den Observer, Template-Save nicht) – für die additive Migration akzeptabel.
            \Platform\Okr\Models\Cycle::class => [
                'starts_at' => ['kind' => ContextDateTimeKind::Start, 'label' => 'Zyklusstart'],
                'ends_at' => ['kind' => ContextDateTimeKind::End, 'label' => 'Zyklusende'],
            ],

            // Hatch-Intakes: hatch_project_intakes.started_at/completed_at (die
            // Tabelle heißt trotz Issue-Titel "Intake-Deadlines" NICHT hatch_intakes).
            // Eine deadline-Spalte existiert auf hatch_project_intakes (Stand dieser
            // Migration) NICHT – daher bewusst kein Deadline-Eintrag ("falls vorhanden"
            // aus dem Issue trifft hier nicht zu). Sollte die Spalte später ergänzt
            // werden, hier 'deadline' => ContextDateTimeKind::Deadline nachtragen.
            \Platform\Hatch\Models\HatchProjectIntake::class => [
                'started_at' => ['kind' => ContextDateTimeKind::Start, 'label' => 'Start'],
                'completed_at' => ['kind' => ContextDateTimeKind::End, 'label' => 'Abschluss'],
            ],

            // Hinweis PlannerProject: Die früheren Spalten planner_projects.starts_at
            // / ends_at existieren NICHT mehr – die Projekt-Laufzeit wurde nach
            // organization_time_periods migriert (Trait Organization\...\HasPlannedPeriod,
            // siehe Migration 2026_06_01_..._migrate_dates_to_organization_time_periods).
            // Ein spalten-basierter Dual-Write ist hier deshalb nicht anwendbar; die
            // Anbindung braucht einen relationsbasierten Adapter im planner-Package und
            // ist bewusst NICHT als (leerlaufende) Spalten-Map eingetragen.
            // \Platform\Planner\Models\PlannerProject::class => [
            //     'starts_at' => ContextDateTimeKind::Start,
            //     'ends_at'   => ContextDateTimeKind::End,
            // ],

        ],

        /*
        |----------------------------------------------------------------------
        | Attachable-Models-Whitelist
        |----------------------------------------------------------------------
        |
        | Whitelist der Model-Klassen, an die frei (also NICHT nur als
        | Spalten-Mirror wie unter `sync`) CoreContextDateTime-Einträge gehängt
        | werden dürfen – z.B. über eine generische "Termin hinzufügen"-UI.
        | Wird von {@see \Platform\Core\Rules\AttachableContextType} geprüft.
        |
        | Lesson Learned aus Issue #147: context_type bei ContextFile wurde nie
        | gegen eine Whitelist validiert – jede beliebige Klasse war ein
        | gültiges morphTo-Ziel. Hier gilt deshalb eine doppelte Prüfung:
        | die Klasse muss (1) in dieser Liste stehen UND (2) das Marker-Interface
        | Platform\Core\Contracts\HasContextDateTimes implementieren (i.d.R. über
        | das Trait Platform\Core\Traits\HasContextDateTimes).
        |
        | Wie bei `sync` gilt: FQCN muss nicht installiert sein, Einträge werden
        | zur Laufzeit per class_exists() geguarded.
        |
        */

        'attachable_models' => [
            // \Platform\Planner\Models\PlannerTask::class,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Presenter-Kanal (gefuehrte Demos / Screencasts)
    |--------------------------------------------------------------------------
    |
    | Statischer Token fuer den oeffentlichen Push-Endpoint POST /api/presenter/push
    | (curl-Clients). Ohne gesetzten Token ist der Endpoint geschlossen (401). Das
    | MCP-Tool core.presenter.POST braucht KEINEN Token — es laeuft ueber die MCP-Auth.
    |
    */

    'presenter' => [
        'token' => env('PRESENTER_TOKEN'),
    ],

];
