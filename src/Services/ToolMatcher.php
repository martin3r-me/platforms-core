<?php

namespace Platform\Core\Services;

/**
 * Gemeinsamer Matcher für Tool- und Skill-Suche (Slice 1 der MCP-Core-Verbesserungen).
 *
 * Bündelt, was vorher doppelt in ToolRegistryService und SkillRegistryService lag:
 * Tokenisierung und das „exact/contains"-Scoring-Idiom. NEU gegenüber dem reinen
 * Lexik-Scorer und damit der eigentliche Mehrwert von Slice 1:
 *
 *   1. Synonym-Expansion (DE↔EN): Query-Token werden um Entsprechungen ergänzt,
 *      damit eine deutsche Anfrage englische Tool-Namen/Tags trifft (und umgekehrt).
 *      Beispiel: „aufgabe" → auch „task", „kunde" → auch „contact".
 *   2. Verb → REST-Kind-Hinweis: „anlegen"→POST, „ändern"→PUT, „auflisten"→GET usw.
 *      Tools des passenden Kinds bekommen bei vorhandenem Treffer einen Bonus.
 *   3. Namespace-Gewicht: Kern-Module ranken bei Gleichstand vor `integrations.*`.
 *
 * Die Feld-Gewichte bleiben beim jeweiligen Service (Tools und Skills gewichten
 * unterschiedlich) — geteilt werden nur die Primitive.
 */
class ToolMatcher
{
    /** Namespaces, die bei Gleichstand hinter Kern-Modulen ranken. */
    private const SECONDARY_NAMESPACES = ['integrations'];

    /** Malus auf einen Treffer aus einem Secondary-Namespace (greift nur bei echtem Treffer). */
    private const SECONDARY_NAMESPACE_PENALTY = 6;

    /** Bonus, wenn das Tool-Kind dem Verb-Hinweis der Query entspricht. */
    private const KIND_BONUS = 7;

    /**
     * Entitäts-Synonyme (DE↔EN), beidseitig. Ein Query-Token wird um seine
     * Entsprechungen erweitert. Bewusst klein gehalten und erweiterbar.
     */
    private const ENTITY_SYNONYMS = [
        'aufgabe' => ['task'], 'aufgaben' => ['task', 'tasks'], 'task' => ['aufgabe'], 'tasks' => ['aufgabe'],
        'projekt' => ['project'], 'projekte' => ['project', 'projects'], 'project' => ['projekt'], 'projects' => ['projekt'],
        'kunde' => ['contact', 'customer'], 'kunden' => ['contact', 'customer', 'contacts'],
        'kontakt' => ['contact'], 'kontakte' => ['contact', 'contacts'], 'contact' => ['kunde'], 'customer' => ['kunde'],
        'nachricht' => ['message'], 'nachrichten' => ['message', 'messages'], 'message' => ['nachricht'],
        'rechnung' => ['invoice'], 'rechnungen' => ['invoice', 'invoices'], 'invoice' => ['rechnung'],
        'termin' => ['event', 'calendar'], 'termine' => ['event', 'calendar'],
        'mail' => ['email'], 'mails' => ['email'], 'email' => ['mail'], 'e-mail' => ['mail'],
        'ticket' => ['tickets'], 'tickets' => ['ticket'],
        'angebot' => ['offer', 'quote'], 'angebote' => ['offer', 'quote'],
    ];

    /** Verb → REST-Kind. Setzt den Kind-Hinweis der Query (erstes Vorkommen gewinnt). */
    private const VERB_KIND = [
        'anlegen' => 'POST', 'erstellen' => 'POST', 'hinzufügen' => 'POST', 'hinzufugen' => 'POST', 'create' => 'POST', 'add' => 'POST',
        'ändern' => 'PUT', 'aendern' => 'PUT', 'bearbeiten' => 'PUT', 'aktualisieren' => 'PUT', 'update' => 'PUT', 'edit' => 'PUT',
        'löschen' => 'DELETE', 'loeschen' => 'DELETE', 'entfernen' => 'DELETE', 'delete' => 'DELETE', 'remove' => 'DELETE',
        'auflisten' => 'GET', 'liste' => 'GET', 'zeigen' => 'GET', 'anzeigen' => 'GET', 'list' => 'GET',
        'suchen' => 'SEARCH', 'finden' => 'SEARCH', 'search' => 'SEARCH', 'find' => 'SEARCH',
    ];

    /**
     * Zerlegt eine Query in Tokens und leitet den Kind-Hinweis ab, inkl. Synonym-Expansion.
     *
     * @return array{tokens: array<string>, kind_hint: ?string}
     */
    public function analyze(string $query): array
    {
        $words = $this->tokenize($query);
        $tokens = $words;
        $kindHint = null;

        foreach ($words as $word) {
            if ($kindHint === null && isset(self::VERB_KIND[$word])) {
                $kindHint = self::VERB_KIND[$word];
            }
            if (isset(self::ENTITY_SYNONYMS[$word])) {
                foreach (self::ENTITY_SYNONYMS[$word] as $synonym) {
                    $tokens[] = $synonym;
                }
            }
        }

        return [
            'tokens' => array_values(array_unique($tokens)),
            'kind_hint' => $kindHint,
        ];
    }

    /**
     * Tokenisiert eine Suchanfrage in Einzelwörter (lowercase, min. 2 Zeichen).
     *
     * @return array<string>
     */
    public function tokenize(string $query): array
    {
        if (trim($query) === '') {
            return [];
        }

        $words = preg_split('/\s+/u', mb_strtolower(trim($query)));

        return array_values(array_filter($words, fn(string $w) => mb_strlen($w) >= 2));
    }

    /**
     * Scored eine Token-Liste gegen eine Liste gewichteter Felder.
     *
     * Jedes Feld ist entweder ein Skalar (`text` + `exact`/`contains`) oder eine
     * Werteliste (`values` + `contains`, max. einmal pro Token).
     *
     * @param array<string> $tokens
     * @param array<array{text?: ?string, values?: array<string>, exact?: int, contains?: int}> $fields
     */
    public function tokenScore(array $tokens, array $fields): int
    {
        if (empty($tokens)) {
            return 0;
        }

        // Felder einmal vorbereiten (lowercase).
        $prepared = [];
        foreach ($fields as $field) {
            if (array_key_exists('values', $field)) {
                $prepared[] = [
                    'values' => array_map('mb_strtolower', $field['values'] ?? []),
                    'contains' => $field['contains'] ?? 0,
                ];
            } else {
                $prepared[] = [
                    'text' => mb_strtolower((string) ($field['text'] ?? '')),
                    'exact' => $field['exact'] ?? 0,
                    'contains' => $field['contains'] ?? 0,
                ];
            }
        }

        $score = 0;
        foreach ($tokens as $token) {
            foreach ($prepared as $field) {
                if (isset($field['values'])) {
                    foreach ($field['values'] as $value) {
                        if ($value !== '' && str_contains($value, $token)) {
                            $score += $field['contains'];
                            break;
                        }
                    }
                    continue;
                }

                $text = $field['text'];
                if ($text === '') {
                    continue;
                }
                if ($text === $token) {
                    $score += $field['exact'];
                } elseif (str_contains($text, $token)) {
                    $score += $field['contains'];
                }
            }
        }

        return $score;
    }

    /**
     * Bonus, wenn das Tool-Kind dem Verb-Hinweis der Query entspricht.
     *
     * @param array{kind_hint?: ?string} $analysis
     */
    public function kindBonus(?string $kind, array $analysis, int $bonus = self::KIND_BONUS): int
    {
        $hint = $analysis['kind_hint'] ?? null;
        if ($hint === null || $kind === null || $kind === '') {
            return 0;
        }

        return mb_strtoupper($kind) === $hint ? $bonus : 0;
    }

    /**
     * Zieht einen echten Treffer aus einem Secondary-Namespace (z.B. integrations.*)
     * leicht zurück, damit Kern-Module bei Gleichstand vorne liegen. Greift nie unter 1,
     * damit ein alleiniger Treffer nicht herausgefiltert wird.
     */
    public function applyNamespacePenalty(int $score, ?string $namespace): int
    {
        if ($score <= 0 || $namespace === null || $namespace === '') {
            return $score;
        }

        if (in_array(mb_strtolower($namespace), self::SECONDARY_NAMESPACES, true)) {
            return max(1, $score - self::SECONDARY_NAMESPACE_PENALTY);
        }

        return $score;
    }
}
