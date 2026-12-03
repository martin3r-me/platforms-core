<?php

namespace Platform\Core\Services\CodeMode;

use RuntimeException;

/**
 * Harter Abbruch eines Sandbox-Laufs aus der Bridge heraus (Slice 6, #8).
 *
 * Für Bedingungen, die den ganzen Lauf beenden sollen — etwa ein überschrittenes
 * Call-Budget. Einzelne Tool-Fehler (z. B. ein Schreibversuch über office.call) sind
 * KEINE Exception, sondern kommen als `{ok:false, error}` zurück, damit das Script
 * sie abfangen kann.
 */
class CodeBridgeException extends RuntimeException
{
}
