<?php

namespace Platform\Core\Services\CodeMode;

/**
 * Platzhalter-Runtime, solange die echte Einbettung (Extism + QuickJS-WASM) fehlt.
 *
 * Bewusst ehrlich: kann kein JS ausführen und wirft {@see CodeRuntimeUnavailable}.
 * So ist der gesamte PHP-Pfad (Tool-Registrierung, Bridge, Audit, Fehlerformat) schon
 * live und testbar, ohne eine lauffähige Runtime vorzutäuschen. Der Austausch gegen
 * ExtismCodeRuntime ist nur ein Binding im CoreServiceProvider.
 */
class StubCodeRuntime implements CodeRuntimeInterface
{
    public function execute(string $source, CodeBridge $bridge, CodeLimits $limits): CodeRuntimeResult
    {
        throw new CodeRuntimeUnavailable(
            'Code-Mode-Runtime ist noch nicht eingebettet (Extism + QuickJS-WASM: ext-ffi + libextism im Image fehlen).'
        );
    }

    public function isAvailable(): bool
    {
        return false;
    }
}
