<?php

namespace Platform\Core\Services;

use Platform\Core\Contracts\DryRunnable;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Models\McpDryRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * dry_run-Probelauf + Freigabe-Token (MCP Slice 5, #7).
 *
 * Zwei Modi:
 *   - native:        Tool implementiert DryRunnable → liefert die Vorschau selbst.
 *   - transactional: Tool deklariert `dry_run = 'transactional'` (reiner DB-Schreiber,
 *                    keine Außenwirkung) → execute() läuft in einer Transaktion, das
 *                    Ergebnis wird als Vorschau erfasst und alles zurückgerollt.
 * Alles andere (Schreib-Tool ohne Deklaration) ist NICHT dry_run-fähig → fail-closed.
 *
 * Ein erfolgreicher Probelauf prägt ein kurzlebiges, einmaliges Token (nur der Hash
 * wird gespeichert). execute(approval_token=…) löst es ein: gebunden an Tool +
 * Argumente (Hash) + User, mit TTL, einmal verwendbar.
 */
class ToolDryRunService
{
    /** Gültigkeitsdauer eines Freigabe-Tokens in Minuten. */
    public const TTL_MINUTES = 10;

    /**
     * Erzeugt eine Vorschau und prägt ein Freigabe-Token.
     *
     * @param array{dry_run?: ?string} $meta Tool-Metadaten (aus dem Registry-Index).
     * @return array{mode:string, preview:array, approval_token:string, expires_at:string}
     *
     * @throws DryRunUnsupported wenn das Tool keinen Probelauf unterstützt.
     */
    public function preview(ToolContract $tool, array $meta, string $toolName, array $args, ToolContext $context): array
    {
        if ($tool instanceof DryRunnable) {
            $mode = 'native';
            $preview = $tool->dryRun($args, $context);
        } elseif (($meta['dry_run'] ?? null) === 'transactional') {
            $mode = 'transactional';
            $preview = $this->simulateTransactional($tool, $args, $context);
        } else {
            throw new DryRunUnsupported();
        }

        [$token, $expiresAt] = $this->mint($toolName, $args, $context, $mode, $preview);

        return [
            'mode' => $mode,
            'preview' => $preview,
            'approval_token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Prüft ein Freigabe-Token und markiert es (bei Gültigkeit) als verbraucht.
     *
     * Einmal-Verwendung: wird VOR der echten Ausführung konsumiert (kein Replay).
     *
     * @return array{valid:bool, reason:?string}
     */
    public function redeem(string $token, string $toolName, array $args, ToolContext $context): array
    {
        $row = McpDryRun::where('token_hash', $this->hash($token))->first();

        if (! $row) {
            return ['valid' => false, 'reason' => 'Token unbekannt.'];
        }
        if ($row->status === 'consumed') {
            return ['valid' => false, 'reason' => 'Token wurde bereits verwendet.'];
        }
        if ($row->status === 'expired' || $row->expires_at->isPast()) {
            if ($row->status !== 'expired') {
                $row->update(['status' => 'expired']);
            }
            return ['valid' => false, 'reason' => 'Token ist abgelaufen — bitte neuen Probelauf machen.'];
        }
        if ($row->tool_name !== $toolName) {
            return ['valid' => false, 'reason' => 'Token gilt für ein anderes Tool.'];
        }
        if ($row->arguments_hash !== $this->argsHash($args)) {
            return ['valid' => false, 'reason' => 'Argumente weichen vom Probelauf ab — bitte neuen Probelauf machen.'];
        }
        if ((string) $row->user_id !== (string) $context->user->getAuthIdentifier()) {
            return ['valid' => false, 'reason' => 'Token gehört einem anderen User.'];
        }

        $row->update(['status' => 'consumed', 'consumed_at' => now()]);

        return ['valid' => true, 'reason' => null];
    }

    /**
     * Deterministischer Hash der (normalisierten) Argumente — bindet Token an genau
     * diese Argumente. Rekursives ksort, damit die Schlüssel-Reihenfolge egal ist.
     */
    public function argsHash(array $args): string
    {
        $this->ksortRecursive($args);

        return hash('sha256', json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function simulateTransactional(ToolContract $tool, array $args, ToolContext $context): array
    {
        DB::beginTransaction();
        try {
            $result = $tool->execute($args, $context);

            return [
                'simulated' => true,
                'would_succeed' => $result->success,
                'result' => $result->success ? $result->data : null,
                'error' => $result->success ? null : $result->error,
            ];
        } finally {
            // IMMER zurückrollen — der Probelauf darf nichts persistieren.
            DB::rollBack();
        }
    }

    /**
     * @return array{0:string, 1:Carbon}
     */
    private function mint(string $toolName, array $args, ToolContext $context, string $mode, array $preview): array
    {
        $token = bin2hex(random_bytes(24));
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        McpDryRun::create([
            'token_hash' => $this->hash($token),
            'user_id' => $context->user->getAuthIdentifier(),
            'team_id' => $context->team?->id,
            'tool_name' => $toolName,
            'arguments_hash' => $this->argsHash($args),
            'mode' => $mode,
            'preview' => $preview,
            'status' => 'pending',
            'expires_at' => $expiresAt,
        ]);

        return [$token, $expiresAt];
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private function ksortRecursive(array &$array): void
    {
        foreach ($array as &$value) {
            if (is_array($value)) {
                $this->ksortRecursive($value);
            }
        }
        unset($value);
        ksort($array);
    }
}
