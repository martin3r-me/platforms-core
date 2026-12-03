<?php

namespace Platform\Core\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit-Satz eines Code-Mode-Laufs (Slice 6, #8).
 *
 * Hält fest, wer wann welches Script (als Hash) laufen ließ, wie viele Tool-Calls/Pläne
 * dabei entstanden, Dauer/Fuel und Status. Konsistent mit der Nachvollziehbarkeit von
 * dry_run ({@see McpDryRun}).
 */
class CodeRun extends Model
{
    protected $table = 'code_runs';

    protected $fillable = [
        'user_id',
        'team_id',
        'source_hash',
        'status',
        'calls_count',
        'plans_count',
        'duration_ms',
        'fuel_used',
        'error',
        'result_preview',
    ];

    protected $casts = [
        'result_preview' => 'array',
        'calls_count' => 'integer',
        'plans_count' => 'integer',
        'duration_ms' => 'integer',
        'fuel_used' => 'integer',
    ];
}
