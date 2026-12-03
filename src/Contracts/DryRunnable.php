<?php

namespace Platform\Core\Contracts;

/**
 * Optionales Interface für Tools, die einen eigenen dry_run-Probelauf liefern (Slice 5, #7).
 *
 * Für Schreib-Tools, bei denen Transaktion+Rollback NICHT reicht — v. a. außenwirksame
 * (Mail, Fremd-API, Datei): hier beschreibt das Tool selbst, was es täte, ganz ohne
 * Nebenwirkung. Tools ohne dieses Interface und ohne Metadaten-Flag `dry_run =
 * 'transactional'` unterstützen keinen Probelauf (fail-closed).
 *
 * WICHTIG: dryRun() darf KEINE Nebenwirkungen auslösen (nichts senden, nichts
 * persistieren) — es berechnet nur die Vorschau.
 */
interface DryRunnable
{
    /**
     * Liefert eine nebenwirkungsfreie Vorschau dessen, was execute() mit denselben
     * Argumenten täte (z. B. before/after, geplante Außenwirkung).
     *
     * @return array strukturierte Vorschau
     */
    public function dryRun(array $arguments, ToolContext $context): array;
}
