<?php

namespace Platform\Core\Services\CodeMode;

/**
 * JS-Runtime als Node-Subprozess (Slice 6, #8).
 *
 * Startet `node resources/codemode/sandbox.mjs` per proc_open und steuert es über
 * stdio-JSON-RPC: das Script ruft die Plattform synchron über `office.*` zurück, diese
 * Runtime bedient die Rückfragen aus der {@see CodeBridge}. Braucht weder FFI noch eine
 * native Lib — nur das node-Binary (auf dem Host vorhanden) und proc_open.
 *
 * Der lebende ToolContext bleibt in PHP (die Bridge); über stdio wandern nur Tool-Name,
 * Argumente und Ergebnisse — keine Credentials. Prozess-pro-Lauf = starke Isolation,
 * passend zum Bedrohungsmodell (eigene Agenten, runaway ≠ feindlich). Zwei Backstops
 * gegen Runaway: vm.timeout im Script (reine Rechenschleifen) und die harte Wall-Clock
 * hier (Prozess-Kill), plus --max-old-space-size als Speicherdeckel.
 */
class NodeSidecarRuntime implements CodeRuntimeInterface
{
    /** Zusätzliche Kulanz über das Script-Timeout hinaus (Start/IO), in ms. */
    private const GRACE_MS = 2000;

    public function execute(string $source, CodeBridge $bridge, CodeLimits $limits): CodeRuntimeResult
    {
        $script = $this->scriptPath();
        if ($script === null) {
            throw new CodeRuntimeUnavailable('Sandbox-Script fehlt: resources/codemode/sandbox.mjs.');
        }
        if (!function_exists('proc_open')) {
            throw new CodeRuntimeUnavailable('proc_open ist deaktiviert — Node-Sidecar nicht ausführbar.');
        }

        $node = (string) (getenv('CODEMODE_NODE_BIN') ?: 'node');
        $maxOldMb = max(32, (int) ($limits->memoryBytes / 1048576));

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open(
            [$node, "--max-old-space-size={$maxOldMb}", $script],
            $descriptors,
            $pipes
        );
        if (!is_resource($process)) {
            throw new CodeRuntimeUnavailable("node konnte nicht gestartet werden ({$node}).");
        }

        $t0 = microtime(true);
        $deadline = $t0 + ($limits->timeoutMs + self::GRACE_MS) / 1000;

        $logs = [];
        $buffer = '';
        $result = null;
        $durationMs = 0;
        $done = false;
        $errorMessage = null;

        try {
            // Run-Nachricht senden.
            $this->writeLine($pipes[0], [
                'type' => 'run',
                'source' => $source,
                'limits' => ['timeoutMs' => $limits->timeoutMs, 'maxCalls' => $limits->maxCalls],
            ]);

            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $stop = false;
            while (!$stop) {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException('Zeitlimit überschritten (Sandbox abgebrochen).');
                }

                $read = [$pipes[1]];
                $write = null;
                $except = null;
                $remaining = max(0.0, $deadline - microtime(true));
                $sec = (int) $remaining;
                $usec = (int) (($remaining - $sec) * 1_000_000);

                $n = @stream_select($read, $write, $except, $sec, $usec);
                if ($n === false) {
                    break;
                }
                if ($n === 0) {
                    continue; // Tick: Deadline oben neu prüfen.
                }

                $chunk = fread($pipes[1], 65536);
                if ($chunk === false || $chunk === '') {
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        $buffer .= (string) stream_get_contents($pipes[1]);
                        $stop = true; // Reststücke unten verarbeiten.
                    }
                } else {
                    $buffer .= $chunk;
                }

                // Vollständige Zeilen verarbeiten.
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                    if ($line === '') {
                        continue;
                    }
                    $msg = json_decode($line, true);
                    if (!is_array($msg)) {
                        continue;
                    }

                    switch ($msg['type'] ?? '') {
                        case 'log':
                            $logs[] = (string) ($msg['message'] ?? '');
                            break;
                        case 'host':
                            // Kann CodeBridgeException werfen (Budget) → beendet den Lauf hart.
                            $this->writeLine($pipes[0], $this->dispatchHost($bridge, $msg));
                            break;
                        case 'done':
                            $result = $msg['result'] ?? null;
                            $durationMs = (int) ($msg['durationMs'] ?? 0);
                            $done = true;
                            $stop = true;
                            break;
                        case 'error':
                            $errorMessage = (string) ($msg['message'] ?? 'Unbekannter Fehler.');
                            $stop = true;
                            break;
                    }
                    if ($stop) {
                        break;
                    }
                }
            }
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            @proc_terminate($process);
            @proc_close($process);
        }

        if ($errorMessage !== null) {
            throw new \RuntimeException('Script-Fehler: ' . $errorMessage);
        }
        if (!$done) {
            throw new \RuntimeException('Sandbox endete ohne Ergebnis.');
        }

        return new CodeRuntimeResult(
            returnValue: $result,
            logs: $logs,
            durationMs: $durationMs > 0 ? $durationMs : (int) ((microtime(true) - $t0) * 1000),
            fuelUsed: null,
        );
    }

    public function isAvailable(): bool
    {
        return $this->scriptPath() !== null && function_exists('proc_open');
    }

    /**
     * Beantwortet eine Host-Rückfrage aus der Bridge.
     *
     * @param array{id?:mixed,method?:string,params?:array} $msg
     * @return array{type:string,id:mixed,ok:bool,value?:mixed,error?:string}
     *
     * @throws CodeBridgeException bei hartem Abbruch (z. B. Call-Budget).
     */
    private function dispatchHost(CodeBridge $bridge, array $msg): array
    {
        $id = $msg['id'] ?? null;
        $method = (string) ($msg['method'] ?? '');
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

        try {
            $value = match ($method) {
                'search' => $bridge->search((string) ($params[0] ?? ''), (int) ($params[1] ?? 5)),
                'call' => $bridge->call((string) ($params[0] ?? ''), (array) ($params[1] ?? [])),
                'plan' => $bridge->plan((string) ($params[0] ?? ''), (array) ($params[1] ?? [])),
                default => throw new \RuntimeException("Unbekannte Host-Methode: {$method}"),
            };

            return ['type' => 'host_result', 'id' => $id, 'ok' => true, 'value' => $value];
        } catch (CodeBridgeException $e) {
            throw $e; // harter Abbruch → bis CodeSandboxService durchreichen
        } catch (\Throwable $e) {
            return ['type' => 'host_result', 'id' => $id, 'ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function writeLine($pipe, array $obj): void
    {
        @fwrite($pipe, json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        @fflush($pipe);
    }

    private function scriptPath(): ?string
    {
        $path = realpath(__DIR__ . '/../../../resources/codemode/sandbox.mjs');

        return ($path !== false && is_file($path)) ? $path : null;
    }
}
