<?php

namespace Platform\Core\Contracts;

/**
 * Ergebnis einer Tool-Ausführung
 * 
 * Standardisiertes Format für Tool-Ergebnisse
 */
class ToolResult
{
    public function __construct(
        public readonly bool $success,
        public readonly mixed $data = null,
        public readonly ?string $error = null,
        public readonly ?string $errorCode = null,
        public readonly array $metadata = [],
        /** @var array<int, array{data: string, mime: string}> Bild-Anhänge (Binärdaten) */
        public readonly array $images = []
    ) {}

    /**
     * Hängt ein Bild an (Binärdaten oder existierender Dateipfad). Mehrfach aufrufbar.
     * Ohne Bilder bleibt die Tool-Antwort exakt wie bisher (nur Text/JSON).
     * Grenzen (Größe/Anzahl/Mime) erzwingt der MCP-Adapter.
     */
    public function withImage(string $binaryOrPath, string $mime = 'image/png'): self
    {
        $binary = $binaryOrPath;
        if (strlen($binaryOrPath) < 4096 && !str_contains($binaryOrPath, "\0") && @is_file($binaryOrPath)) {
            $binary = (string) file_get_contents($binaryOrPath);
        }

        return new self(
            $this->success,
            $this->data,
            $this->error,
            $this->errorCode,
            $this->metadata,
            [...$this->images, ['data' => $binary, 'mime' => $mime]]
        );
    }

    /**
     * Erstellt ein erfolgreiches Ergebnis
     */
    public static function success(mixed $data = null, array $metadata = []): self
    {
        return new self(true, $data, null, null, $metadata);
    }

    /**
     * Erfolgreiche LISTEN-Antwort in der einheitlichen Konvention (Slice 4, #3):
     * { items: [...], count: <int>, next_offset: <int|null> }.
     *
     * Opt-in für NEUE List-Tools — bestehende Shapes ({projects,count}, {tools,count}, …)
     * werden bewusst NICHT retrofittet (das bräche Konsumenten). Die Konventions-Keys
     * (items/count/next_offset) gewinnen immer gegenüber $extra. next_offset = Start-Offset
     * der nächsten Seite, oder null am Ende.
     *
     * @param array<int, mixed> $items    Die Elemente der aktuellen Seite.
     * @param int|null           $count    Gesamt-/Seitenanzahl; null → count($items).
     * @param int|null           $nextOffset Offset der Folgeseite; null = keine weitere Seite.
     * @param array              $extra    Zusätzliche Top-Level-Keys (z. B. Summary/Facets).
     */
    public static function list(
        array $items,
        ?int $count = null,
        ?int $nextOffset = null,
        array $extra = [],
        array $metadata = [],
    ): self {
        $data = array_merge($extra, [
            'items' => array_values($items),
            'count' => $count ?? count($items),
            'next_offset' => $nextOffset,
        ]);

        return new self(true, $data, null, null, $metadata);
    }

    /**
     * Alias für error() – Backwards-Kompatibilität
     */
    public static function failure(string $error, ?string $code = null, array $metadata = []): self
    {
        return static::error($error, $code, $metadata);
    }

    /**
     * Strukturierter Fehler im einheitlichen Format (Slice 2, #4).
     *
     * Ergänzt message + code um die optionalen Felder field/expected/example (und
     * beliebige weitere via $extra, z. B. `suggestions`). Die Zusatzfelder landen
     * über den Metadata-Merge in toArray() unter `error`, sodass die Antwort einheitlich
     * aussieht: { ok:false, error:{ message, code, field?, expected?, example?, ... } }.
     *
     * Umgeht bewusst die Heuristik von error() (klare Zuordnung message↔code).
     */
    public static function invalid(
        string $message,
        string $code = 'INVALID_PAYLOAD',
        ?string $field = null,
        ?string $expected = null,
        mixed $example = null,
        array $extra = [],
    ): self {
        $details = $extra;
        if ($field !== null) {
            $details['field'] = $field;
        }
        if ($expected !== null) {
            $details['expected'] = $expected;
        }
        if ($example !== null) {
            $details['example'] = $example;
        }

        return new self(false, null, $message, $code, $details);
    }

    /**
     * Erstellt ein Fehler-Ergebnis
     */
    public static function error(string $error, ?string $code = null, array $metadata = []): self
    {
        // Backwards-/Usage-Kompatibilität:
        // In vielen Tools wird (fälschlich) die Reihenfolge (code, message) verwendet.
        // Erkenne diesen Fall heuristisch und swap, damit error=message und errorCode=code stimmt.
        $looksLikeCode = static function (?string $s): bool {
            return is_string($s) && $s !== '' && (bool) preg_match('/^[A-Z0-9_.-]+$/', $s);
        };
        $looksLikeMessage = static function (?string $s): bool {
            if (!is_string($s) || $s === '') return false;
            // Message enthält typischerweise Leerzeichen/Zeichen und ist länger als ein Code
            return strlen($s) > 12 || str_contains($s, ' ') || str_contains($s, ':');
        };

        if ($code !== null && $looksLikeCode($error) && $looksLikeMessage($code)) {
            // swap: ($error=code, $code=message) -> ($message, $code)
            return new self(false, null, $code, $error, $metadata);
        }

        return new self(false, null, $error, $code, $metadata);
    }

    /**
     * Konvertiert zu Array (für JSON-Response)
     */
    public function toArray(): array
    {
        $result = [
            'ok' => $this->success,
        ];

        if ($this->success) {
            $result['data'] = $this->data;
            if (!empty($this->metadata)) {
                $result['metadata'] = $this->metadata;
            }
        } else {
            $result['error'] = [
                'message' => $this->error,
            ];
            if ($this->errorCode) {
                $result['error']['code'] = $this->errorCode;
            }
            if (!empty($this->metadata)) {
                $result['error'] = array_merge($result['error'], $this->metadata);
            }
        }

        return $result;
    }
}

