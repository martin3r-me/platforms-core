<?php

namespace Platform\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein dry_run-Probelauf: Vorschau + einmaliges Freigabe-Token (MCP Slice 5, #7).
 *
 * @property string $token_hash
 * @property int $user_id
 * @property int|null $team_id
 * @property string $tool_name
 * @property string $arguments_hash
 * @property string $mode
 * @property array|null $preview
 * @property string $status
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $consumed_at
 */
class McpDryRun extends Model
{
    protected $table = 'mcp_dry_runs';

    protected $fillable = [
        'token_hash',
        'user_id',
        'team_id',
        'tool_name',
        'arguments_hash',
        'mode',
        'preview',
        'status',
        'expires_at',
        'consumed_at',
    ];

    protected $casts = [
        'preview' => 'array',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
