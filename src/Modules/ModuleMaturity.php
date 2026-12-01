<?php

namespace Platform\Core\Modules;

/**
 * Reifegrad eines Moduls — die zentrale Governance-Achse.
 *
 * Jedes Modul deklariert seinen Reifegrad bei der Registrierung
 * (PlatformCore::registerModule(['maturity' => …])) und meldet ihn damit im
 * Core an. Der *deklarierte* Wert regiert das Verhalten (Agenten-Haltung,
 * Feature-Modul-Routing, Zusagen); ein später berechneter Score berät nur und
 * ändert das Verhalten nie automatisch.
 *
 * `undeclared` ist kein echter Lebenszyklus-Zustand, sondern das Signal „Modul
 * hat (noch) keinen Reifegrad deklariert" — Übergangszustand, bis alle Module
 * umgestellt sind; danach wird die Deklaration zur harten Pflicht.
 *
 * Konvention/Hintergrund: siehe Memory module_maturity_governance.
 */
enum ModuleMaturity: string
{
    case Undeclared = 'undeclared';
    case Sandbox = 'sandbox';
    case Beta = 'beta';
    case V1 = 'v1';
    case Lts = 'lts';
    case Deprecated = 'deprecated';

    /** Menschliche Bezeichnung (de). */
    public function label(): string
    {
        return match ($this) {
            self::Undeclared => 'Nicht deklariert',
            self::Sandbox => 'Sandbox',
            self::Beta => 'Beta',
            self::V1 => 'Stabil (v1)',
            self::Lts => 'Reif (LTS)',
            self::Deprecated => 'Auslaufend',
        };
    }

    /** Position in der Härtungslinie (für Delta/Score-Vergleiche). */
    public function rank(): int
    {
        return match ($this) {
            self::Undeclared => 0,
            self::Sandbox => 1,
            self::Beta => 2,
            self::V1 => 3,
            self::Lts => 4,
            self::Deprecated => 5,
        };
    }

    /** Ab hier gilt ein Vertrag: abwärtskompatibel, Änderungen nur gated. */
    public function isHardened(): bool
    {
        return $this === self::V1 || $this === self::Lts;
    }

    /** Fluid: Änderungen dürfen direkt in den Bau-Loop (Sandbox/Beta). */
    public function isFluid(): bool
    {
        return $this === self::Sandbox || $this === self::Beta;
    }

    /** Tolerant parsen; unbekannt/null → Undeclared (nie Exception). */
    public static function fromName(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::Undeclared;
        }

        return self::tryFrom(strtolower(trim($value))) ?? self::Undeclared;
    }
}
