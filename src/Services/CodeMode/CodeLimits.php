<?php

namespace Platform\Core\Services\CodeMode;

/**
 * Ressourcengrenzen für einen Code-Mode-Lauf (Slice 6, #8).
 *
 * Bedrohungsmodell: eigene Agenten/Claude, runaway ≠ feindlich. Die Grenzen schützen
 * also vor Endlosschleifen / Speicherfraß / DB-Hämmern, nicht vor adversariellem Code.
 * Wall-Clock + Memory setzt die WASM-Runtime durch; das Call-Budget die PHP-Bridge.
 */
final class CodeLimits
{
    // Großzügig: der Sinn von Code Mode ist das Verketten MEHRERER Lese-Calls, und jeder
    // office.call blockiert, während PHP das echte Tool ausführt (DB/Permission). Die
    // Zeit ist also überwiegend legitime Plattform-Arbeit, nicht Script-Rechenzeit.
    public const DEFAULT_TIMEOUT_MS = 10000;
    public const MAX_TIMEOUT_MS = 30000;
    public const DEFAULT_MEMORY_BYTES = 67108864; // 64 MiB
    public const DEFAULT_MAX_CALLS = 50;

    public function __construct(
        public readonly int $timeoutMs = self::DEFAULT_TIMEOUT_MS,
        public readonly int $memoryBytes = self::DEFAULT_MEMORY_BYTES,
        public readonly int $maxCalls = self::DEFAULT_MAX_CALLS,
    ) {
    }

    /**
     * Baut Limits aus optionalem User-Wunsch, hart gedeckelt.
     */
    public static function fromRequest(?int $timeoutMs = null): self
    {
        $timeout = $timeoutMs ?? self::DEFAULT_TIMEOUT_MS;
        $timeout = max(1, min($timeout, self::MAX_TIMEOUT_MS));

        return new self(timeoutMs: $timeout);
    }
}
