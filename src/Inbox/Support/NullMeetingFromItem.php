<?php

namespace Platform\Core\Inbox\Support;

use Platform\Core\Inbox\Contracts\MeetingFromItem;
use Platform\Core\Inbox\Models\InboxItem;

/**
 * Default-Naht: gathering ist nicht da, aus einem Termin lässt sich (noch) kein
 * Meeting machen. gathering bindet die echte Impl und überschreibt diese.
 */
class NullMeetingFromItem implements MeetingFromItem
{
    public function available(): bool
    {
        return false;
    }

    public function fromItem(InboxItem $item, int $userId): bool
    {
        return false;
    }
}
