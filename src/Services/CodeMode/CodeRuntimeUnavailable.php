<?php

namespace Platform\Core\Services\CodeMode;

use RuntimeException;

/**
 * Signalisiert, dass keine lauffähige JS-Runtime eingebettet ist (Slice 6, #8).
 *
 * Wird vom {@see StubCodeRuntime} geworfen, solange Extism/QuickJS-WASM (ext-ffi +
 * libextism im Image) noch nicht verdrahtet ist. Der `code`-Tool fängt das und meldet
 * es als sauberen Fehler, statt zu crashen.
 */
class CodeRuntimeUnavailable extends RuntimeException
{
}
