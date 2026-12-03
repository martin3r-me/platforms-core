<?php

namespace Platform\Core\Services\CodeMode;

/**
 * Ergebnis eines Sandbox-Laufs, wie es die JS-Runtime zurückgibt (Slice 6, #8).
 *
 * `return <wert>` am Ende des Scripts landet in {@see $returnValue}; console.log in
 * {@see $logs}. Tool-Calls/Pläne zählt die Bridge separat mit (siehe CodeBridge).
 */
final class CodeRuntimeResult
{
    /**
     * @param mixed            $returnValue Rückgabewert des Scripts (JSON-serialisierbar).
     * @param array<int,string> $logs       console.log-Ausgaben in Reihenfolge.
     * @param int              $durationMs  Laufzeit in Millisekunden.
     * @param int|null         $fuelUsed    Verbrauchtes Instruction-Fuel (falls die Runtime es liefert).
     */
    public function __construct(
        public readonly mixed $returnValue = null,
        public readonly array $logs = [],
        public readonly int $durationMs = 0,
        public readonly ?int $fuelUsed = null,
    ) {
    }
}
