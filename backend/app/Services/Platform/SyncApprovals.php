<?php

namespace App\Services\Platform;

use App\Models\ApprovalRequest;
use App\Models\LoyaltyOtp;
use App\Services\Crm\LoyaltyRedemption;

/**
 * Who approved a copied write. A one-time token (a supervisor's approval, or the customer's OTP for loyalty points) is
 * checked and used up on the server that took the bill. The store's other server cannot check it again: its own copy
 * of the approval has another token. So the sender adds the approval itself, and the receiver keeps it with the bill.
 *
 * Read only in a replay that proved it comes from the store's other server (AuthenticateSyncReplay sets the
 * attribute after checking the node's keys, and drops this field from every other request).
 */
class SyncApprovals
{
    public const FIELD = '_syncApprovals';

    public static function replaying(): bool
    {
        return (bool) request()->attributes->get('authenticated_sync_replay');
    }

    /** Sender: a queued write's payload, with the approvals its tokens stand for. */
    public static function attach(array $payload): array
    {
        unset($payload[self::FIELD]); // Never what the original request claimed.
        $tokens = array_filter([$payload['approvalToken'] ?? null, $payload['creditApprovalToken'] ?? null, $payload['loyaltyRedeem']['approvalToken'] ?? null],
            fn ($token) => is_string($token) && $token !== '');
        $given = [];
        if ($tokens) {
            $given = ApprovalRequest::withoutGlobalScopes()->with('decider:id,name,username')->whereIn('token_hash', array_map(self::key(...), array_values($tokens)))->get()
                ->mapWithKeys(fn (ApprovalRequest $a) => [$a->token_hash => ['id' => $a->id,
                    ...$a->only(['action', 'channel', 'requested_percent', 'approved_percent', 'amount', 'reason_code', 'note', 'decision_note']),
                    'decided_at' => $a->decided_at?->toIso8601String(), 'approver' => $a->decider?->username, 'approver_name' => $a->decider?->name]])->all();
        }
        $otpToken = $payload['loyaltyRedeem']['otpToken'] ?? null;
        if (is_string($otpToken) && $otpToken !== '' && ($otp = LoyaltyOtp::withoutGlobalScopes()->where('token_hash', LoyaltyRedemption::hash($otpToken))->first())) {
            $given[self::key($otpToken)] = [...$otp->only(['channel', 'sent_to', 'points']), 'amount' => (float) $otp->amount, 'verified_at' => $otp->verified_at?->toIso8601String()];
        }

        return $given ? [...$payload, self::FIELD => $given] : $payload;
    }

    /** Receiver: the approval that came along for this token, if any. */
    public static function given(?string $token): ?array
    {
        $given = $token && self::replaying() ? (request()->attributes->get('sync_approvals')[self::key($token)] ?? null) : null;

        return is_array($given) ? $given : null;
    }

    private static function key(string $token): string
    {
        return hash('sha256', $token);
    }
}
