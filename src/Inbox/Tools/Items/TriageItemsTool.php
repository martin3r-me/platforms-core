<?php

namespace Platform\Core\Inbox\Tools\Items;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Inbox\Enums\Status;
use Platform\Core\Inbox\Models\InboxItem;
use Platform\Core\Inbox\Services\TriageService;

/**
 * Bulk triage one or more inbox items in a single call. Actions:
 *   - done:    status=done, handled_at=now
 *   - ignored: status=ignored, handled_at=now
 *   - snooze:  status=snoozed, snoozed_until=now+hours
 *   - new:     re-open (status=new, handled_at=null, snoozed_until=null)
 *
 * Target is either explicit ids (scope=selected, the default) or every open
 * item of the user (scope=all, optionally filtered by channel) — the latter
 * mirrors the UI gesture „Alle erledigt" and removes the need to list ids first.
 *
 * Idempotent: re-triaging an already-done item is a no-op.
 */
class TriageItemsTool implements ToolContract, ToolMetadataContract
{
    public function getName(): string
    {
        return 'inbox.items.triage.POST';
    }

    public function getDescription(): string
    {
        return 'Triagiert Inbox-Items in einem Call: action=done|ignored|snooze|new. '
            . 'Ziel: scope=selected (Default, braucht ids) oder scope=all (alle offenen '
            . 'Items des Users, optional nach channel gefiltert — wie „Alle erledigt"). '
            . 'snooze braucht zusätzlich hours (default 4). Idempotent.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'ids' => [
                    'type' => 'array',
                    'description' => 'Inbox-Item-IDs (erforderlich bei scope=selected).',
                    'items' => ['type' => 'integer'],
                ],
                'scope' => [
                    'type' => 'string',
                    'description' => 'selected (per ids, Default) oder all (alle offenen Items des Users).',
                    'enum' => ['selected', 'all'],
                ],
                'channel' => [
                    'type' => 'string',
                    'description' => 'Nur bei scope=all: auf einen Kanal einschränken (z. B. mail, meeting).',
                ],
                'action' => [
                    'type' => 'string',
                    'enum' => ['done', 'ignored', 'snooze', 'new'],
                ],
                'hours' => [
                    'type' => 'integer',
                    'description' => 'Snooze-Dauer in Stunden (nur für action=snooze). Default: 4.',
                    'minimum' => 1,
                    'maximum' => 720,
                ],
            ],
            'required' => ['action'],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        if (!$context->user) {
            return ToolResult::error('AUTH_ERROR', 'Benutzer nicht authentifiziert.');
        }

        $ids = array_filter(array_map('intval', (array) ($arguments['ids'] ?? [])));
        $action = (string) ($arguments['action'] ?? '');
        $scope = (string) ($arguments['scope'] ?? 'selected');
        $channel = isset($arguments['channel']) ? (string) $arguments['channel'] : null;
        $hours = max(1, (int) ($arguments['hours'] ?? 4));

        if ($action === '') {
            return ToolResult::error('VALIDATION_ERROR', 'action ist erforderlich.');
        }

        $payload = match ($action) {
            'done' => ['status' => Status::Done->value, 'handled_at' => now(), 'snoozed_until' => null],
            'ignored' => ['status' => Status::Ignored->value, 'handled_at' => now(), 'snoozed_until' => null],
            'snooze' => ['status' => Status::Snoozed->value, 'snoozed_until' => now()->addHours($hours)],
            'new' => ['status' => Status::New->value, 'handled_at' => null, 'snoozed_until' => null],
            default => null,
        };
        if ($payload === null) {
            return ToolResult::error('VALIDATION_ERROR', "Unknown action: $action");
        }

        // scope=all: alle offenen (new|snoozed) Items des Users, optional nach Kanal.
        // action=done läuft über den kanonischen TriageService (gleiche Semantik wie
        // die UI-Geste „Alle erledigt"); andere Aktionen setzen das Payload direkt.
        if ($scope === 'all') {
            if ($action === 'done') {
                $teamId = $context->team?->id ?? $context->user->currentTeam?->id;
                if (!$teamId) {
                    return ToolResult::error('VALIDATION_ERROR', 'Kein Team im Kontext für scope=all.');
                }
                $updated = app(TriageService::class)->markAllDoneForUser(
                    (int) $context->user->id,
                    (int) $teamId,
                    $channel,
                );
            } else {
                $updated = InboxItem::query()
                    ->where('user_id', $context->user->id)
                    ->whereIn('status', [Status::New->value, Status::Snoozed->value])
                    ->when($channel !== null, fn ($q) => $q->where('channel', $channel))
                    ->update($payload);
            }

            return ToolResult::success([
                'action' => $action,
                'scope' => 'all',
                'channel' => $channel,
                'updated_count' => $updated,
            ]);
        }

        if (empty($ids)) {
            return ToolResult::error('VALIDATION_ERROR', 'ids sind bei scope=selected erforderlich.');
        }

        $updated = InboxItem::query()
            ->where('user_id', $context->user->id)
            ->whereIn('id', $ids)
            ->update($payload);

        return ToolResult::success([
            'action' => $action,
            'scope' => 'selected',
            'updated_count' => $updated,
            'requested_ids' => $ids,
        ]);
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'action',
            'tags' => ['inbox', 'items', 'triage', 'bulk'],
            'read_only' => false,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'write',
            'idempotent' => true,
        ];
    }
}
