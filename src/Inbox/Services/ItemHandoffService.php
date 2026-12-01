<?php

namespace Platform\Core\Inbox\Services;

use Platform\Core\Inbox\Contracts\ItemHandoff;
use Platform\Core\Inbox\Contracts\MeetingFromItem;
use Platform\Core\Inbox\Models\InboxItem;

/**
 * Core-ItemHandoff-Naht, implementiert über den bestehenden InboxHandoffService.
 * Löst das Item per ID auf und delegiert an die erprobte Planner-/Helpdesk-Übergabe
 * (idempotent). So übergibt home ohne Inbox-Model und ohne Ziel-Modul-Wissen.
 *
 * Ziel „meeting" (aus einem Termin ein Gathering machen) läuft über die eigene
 * MeetingFromItem-Naht — gathering besitzt das Erzeugen, Core bleibt dünn.
 */
class ItemHandoffService implements ItemHandoff
{
    public function available(string $target): bool
    {
        $svc = app(InboxHandoffService::class);

        return match ($target) {
            'task'    => $svc->plannerAvailable(),
            'ticket'  => $svc->helpdeskAvailable(),
            'meeting' => app(MeetingFromItem::class)->available(),
            default   => false,
        };
    }

    public function handoff(int $itemId, string $target): bool
    {
        $item = InboxItem::find($itemId);
        if (! $item) {
            return false;
        }

        $userId = (int) $item->user_id;

        // Termin → Meeting: eigene Naht, gathering erzeugt das host-lose Meeting.
        if ($target === 'meeting') {
            return app(MeetingFromItem::class)->fromItem($item, $userId);
        }

        $svc = app(InboxHandoffService::class);

        $result = match ($target) {
            'task'   => $svc->itemToPlannerTask($item, $userId),
            'ticket' => $svc->itemToHelpdeskTicket($item, $userId),
            default  => null,
        };

        return $result !== null;
    }
}
