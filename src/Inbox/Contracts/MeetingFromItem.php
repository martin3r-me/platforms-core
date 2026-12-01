<?php

namespace Platform\Core\Inbox\Contracts;

use Platform\Core\Inbox\Models\InboxItem;

/**
 * Materialisierungs-Naht: aus einem Termin-Inbox-Item (Kanal „meeting", z. B. aus
 * dem Outlook-Kalender) ein echtes Meeting im gathering-Modul machen.
 *
 * Der Consumer (home) kennt weder das Meeting-Model noch gathering — er nennt nur
 * die Item-ID (über die ItemHandoff-Naht, Ziel „meeting"). Das Erzeugen (host-los,
 * Titel/Termin aus dem Item, idempotent per inbox_item_id) besitzt gathering.
 *
 * Ohne gathering ist NullMeetingFromItem gebunden — available() ist false, nichts bricht.
 */
interface MeetingFromItem
{
    /** Ist das gathering-Modul da und das Ziel bedienbar? */
    public function available(): bool;

    /** Aus dem Termin ein (host-loses) Meeting machen; true bei Erfolg. Idempotent. */
    public function fromItem(InboxItem $item, int $userId): bool;
}
