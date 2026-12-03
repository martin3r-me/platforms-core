<?php

namespace Platform\Core\Inbox\Tools\Items;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Inbox\Models\InboxItem;
use Platform\Core\Inbox\Models\InboxItemHandoff;
use Platform\Core\Inbox\Services\InboxHandoffService;

/**
 * Item-level handoff: turn an inbox item into a Planner-Task, a
 * Helpdesk-Ticket or a (host-less) Gathering-Meeting. Idempotent — if a
 * handoff of that kind already exists, the existing one is reused (no
 * duplicate target row). The meeting path runs over the MeetingFromItem
 * seam (owned by gathering); without that module it reports unavailable.
 */
class HandoffTool implements ToolContract, ToolMetadataContract
{
    public function getName(): string
    {
        return 'inbox.items.handoff.POST';
    }

    public function getDescription(): string
    {
        return 'Erzeugt aus einem Inbox-Item einen Planner-Task, ein Helpdesk-Ticket '
            . 'oder ein (host-loses) Gathering-Meeting (kind=gathering_meeting, nur bei '
            . 'Termin-Items). Idempotent — vorhandene Handoffs werden wiederverwendet.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'item_id' => ['type' => 'integer'],
                'kind' => ['type' => 'string', 'enum' => ['planner_task', 'helpdesk_ticket', 'gathering_meeting']],
            ],
            'required' => ['item_id', 'kind'],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        if (!$context->user) {
            return ToolResult::error('AUTH_ERROR', 'Benutzer nicht authentifiziert.');
        }

        $item = InboxItem::query()
            ->where('id', (int) ($arguments['item_id'] ?? 0))
            ->where('user_id', $context->user->id)
            ->first();
        if (!$item) {
            return ToolResult::error('NOT_FOUND', 'Item nicht gefunden oder kein Zugriff.');
        }

        $kind = (string) ($arguments['kind'] ?? '');

        // Meeting läuft über die MeetingFromItem-Naht (gathering), nicht über den
        // InboxHandoffService. Erzeugung ist idempotent per inbox_item_id; die Handoff-
        // Zeile wird dort best-effort geschrieben, deshalb danach nachgeschlagen.
        if ($kind === InboxItemHandoff::KIND_GATHERING_MEETING) {
            $meetingFrom = app(\Platform\Core\Inbox\Contracts\MeetingFromItem::class);
            if (! $meetingFrom->available()) {
                return ToolResult::error('EXECUTION_ERROR', 'Handoff nicht möglich — Meeting-Modul (gathering) fehlt.');
            }
            if (! $meetingFrom->fromItem($item, $context->user->id)) {
                return ToolResult::error('EXECUTION_ERROR', 'Meeting-Handoff fehlgeschlagen.');
            }
            $handoff = InboxItemHandoff::query()
                ->where('inbox_item_id', $item->id)
                ->where('kind', InboxItemHandoff::KIND_GATHERING_MEETING)
                ->latest('id')
                ->first();

            return ToolResult::success([
                'item_id' => $item->id,
                'kind' => InboxItemHandoff::KIND_GATHERING_MEETING,
                'target_type' => $handoff?->target_type ?? 'gathering_meeting',
                'target_id' => $handoff?->target_id,
                'created_at' => $handoff?->created_at?->toIso8601String(),
            ]);
        }

        $svc = app(InboxHandoffService::class);

        $handoff = match ($kind) {
            InboxItemHandoff::KIND_PLANNER_TASK => $svc->itemToPlannerTask($item, $context->user->id),
            InboxItemHandoff::KIND_HELPDESK_TICKET => $svc->itemToHelpdeskTicket($item, $context->user->id),
            default => null,
        };

        if ($handoff === null) {
            return ToolResult::error('EXECUTION_ERROR', 'Handoff nicht möglich — Zielmodul fehlt oder Handoff fehlgeschlagen.');
        }

        return ToolResult::success([
            'item_id' => $item->id,
            'kind' => $handoff->kind,
            'target_type' => $handoff->target_type,
            'target_id' => $handoff->target_id,
            'created_at' => $handoff->created_at?->toIso8601String(),
        ]);
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'action',
            'tags' => ['inbox', 'handoff', 'planner', 'helpdesk', 'gathering', 'meeting'],
            'read_only' => false,
            'requires_auth' => true,
            'requires_team' => true,
            'risk_level' => 'write',
            'idempotent' => true,
        ];
    }
}
