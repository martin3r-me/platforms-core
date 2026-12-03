<?php

namespace Platform\Core\Services\CodeMode;

/**
 * Austauschbare JS-Runtime für Code Mode (Slice 6, #8).
 *
 * Der gesamte PHP-Teil (CodeTool, Bridge, Audit, Limits) hängt nur an diesem Interface.
 * Erste Implementierung: {@see StubCodeRuntime} (Runtime noch nicht verdrahtet). Ziel:
 * eine Extism-/QuickJS-WASM-Implementierung — das Umschalten ist dann nur ein Binding
 * im CoreServiceProvider.
 *
 * Die Implementierung bindet ein globales `office`-Objekt in den Sandbox-Scope, dessen
 * Methoden auf die {@see CodeBridge} zeigen:
 *   office.search(query)      → CodeBridge::search()
 *   office.call(tool, args)   → CodeBridge::call()   (nur read-only, sonst Fehler)
 *   office.plan(tool, args)   → CodeBridge::plan()   (dry_run → approval_token)
 * Schreiben kann die Sandbox NICHT — der Commit (execute mit approval_token) passiert
 * außerhalb, zurück beim Aufrufer.
 */
interface CodeRuntimeInterface
{
    /**
     * Führt JS-Quelltext in der Sandbox aus.
     *
     * @throws CodeRuntimeUnavailable wenn keine lauffähige Runtime eingebettet ist.
     */
    public function execute(string $source, CodeBridge $bridge, CodeLimits $limits): CodeRuntimeResult;

    /**
     * Ist eine lauffähige Runtime eingebettet? (false beim Stub.)
     */
    public function isAvailable(): bool;
}
