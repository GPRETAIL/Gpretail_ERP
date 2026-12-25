<?php

namespace App\Services\Platform;

use App\Models\User;
use App\Services\Approvals\ApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Passwords, PINs and keys in the queue of writes for the store's other server (sync_outbox).
 * - What the other server does not need is never queued: a password typed to confirm something, and the PIN of an
 *   approval, which was checked here.
 * - A new approval PIN goes as its hash, the way it is kept with the user.
 * - What must be set there too (a message key, the staff app's first PIN) waits encrypted, as the whole payload does,
 *   and is taken out once it was sent.
 */
class SyncSecrets
{
    private const PIN_PATH = '/approvals/pin';

    private const PIN_APPROVE_PATH = '/approvals/pin-approve';

    private const PIN_HASH = 'approval_pin_hash';

    /** Never queued. */
    private const NOT_NEEDED = ['password', 'password_confirmation', 'currentPassword', 'current_password', 'einvoicePassword', 'gstAccessKey'];

    /** Taken out of a write once it was sent. */
    private const SECRETS = [...self::NOT_NEEDED, self::PIN_HASH, 'pin', 'current_pin', 'new_pin', 'newPassword', 'auth_key', 'access_token', 'smtp_password',
        'client_password', 'encryptionPassword', 'ociSecretAccessKey', 'approvalToken', 'creditApprovalToken', 'otpToken'];

    /** What is queued of a write. $pinHash: the approval PIN hash of the person who made it, after the write. */
    public static function forQueue(string $path, array $payload, ?string $pinHash): array
    {
        if ($path === self::PIN_PATH) {
            return $pinHash ? [self::PIN_HASH => $pinHash] : [];
        }
        $payload = array_diff_key($payload, array_flip(self::NOT_NEEDED));
        if ($path === self::PIN_APPROVE_PATH) {
            unset($payload['pin']);
        }

        return $payload;
    }

    /** What is sent of a queued write. The page's own check wants a PIN; the other server does not compare it (ApprovalService::verifyPin). */
    public static function forSending(string $path, array $payload): array
    {
        return $path === self::PIN_APPROVE_PATH ? [...$payload, 'pin' => 'checked'] : $payload;
    }

    /** A sent write without its secrets, at any depth. */
    public static function strip(array $payload): array
    {
        $kept = [];
        foreach ($payload as $key => $value) {
            if (! in_array($key, self::SECRETS, true)) {
                $kept[$key] = is_array($value) ? self::strip($value) : $value;
            }
        }

        return $kept;
    }

    /** Receiver, in a trusted replay only: the approval PIN a person set on the other server. Null: any other write. */
    public static function receivePin(Request $request, string $path, User $actor): ?JsonResponse
    {
        $hash = $request->input(self::PIN_HASH);
        if ($path !== self::PIN_PATH || ! is_string($hash)) {
            return null;
        }
        abort_unless((password_get_info($hash)['algo'] ?? null) !== null, 422, 'The approval PIN could not be read.');
        // Someone who has no account on this server needs no PIN here.
        if (in_array($actor->role, ApprovalService::APPROVER_ROLES, true)) {
            $actor->forceFill([self::PIN_HASH => $hash])->save();
        }

        return response()->json(['success' => true, 'message' => 'Approval PIN saved.']);
    }
}
