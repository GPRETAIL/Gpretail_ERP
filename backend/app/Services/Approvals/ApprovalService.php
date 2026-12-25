<?php

namespace App\Services\Approvals;

use App\Exceptions\ApprovalRequiredException;
use App\Models\ApprovalLimit;
use App\Models\ApprovalRequest;
use App\Models\Barcode;
use App\Models\CustomerPrice;
use App\Models\Product;
use App\Models\User;
use App\Services\Platform\SyncApprovals;
use App\Services\Tenancy\StoreContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Discount / refund / credit-sale approvals. A store's approval_limits rows switch the feature on; a store
 * without rows keeps the old behaviour. Limits are per role; a missing role row falls back to
 * RECOMMENDED. Approvals end in a single-use token the sale/return must present, and the server
 * re-checks it against the actual basket, so the screen cannot be bypassed via the API.
 */
class ApprovalService
{
    public const ACTIONS = ['pos_discount', 'pos_refund', 'pos_credit', 'delivery_short', 'bill_reprint', 'loyalty_redeem'];

    /** Roles that approve on their own authority (and so hand over a short delivery without asking anyone). */
    public const APPROVER_ROLES = ['supervisor', 'manager', 'admin', 'super_admin'];

    /** Lowest to highest authority; admins are always unlimited. */
    public const ROLE_ORDER = ['user', 'staff', 'store_user', 'warehouse_user', 'accountant', 'cashier', 'sales', 'supervisor', 'manager', 'admin', 'super_admin'];

    public const RECOMMENDED = [
        'cashier' => ['max_discount_percent' => 5, 'max_refund_amount' => 0, 'max_credit_amount' => 0, 'allow_no_receipt_refund' => false],
        'sales' => ['max_discount_percent' => 5, 'max_refund_amount' => 0, 'max_credit_amount' => 0, 'allow_no_receipt_refund' => false],
        'store_user' => ['max_discount_percent' => 5, 'max_refund_amount' => 0, 'max_credit_amount' => 0, 'allow_no_receipt_refund' => false],
        'supervisor' => ['max_discount_percent' => 10, 'max_refund_amount' => 2000, 'max_credit_amount' => 5000, 'allow_no_receipt_refund' => false],
        'manager' => ['max_discount_percent' => 20, 'max_refund_amount' => 10000, 'max_credit_amount' => 25000, 'allow_no_receipt_refund' => true],
    ];

    private const TOKEN_TTL_MINUTES = 30;

    private const PENDING_TTL_MINUTES = 15;

    public function enabled(int $storeId): bool
    {
        return ApprovalLimit::withoutGlobalScopes()->where('store_id', $storeId)->exists();
    }

    /** @return array{max_discount_percent: ?float, max_refund_amount: ?float, max_credit_amount: ?float, allow_no_receipt_refund: bool} */
    public function limitFor(User $user, int $storeId): array
    {
        if (in_array($user->role, ['admin', 'super_admin'], true)) {
            return ['max_discount_percent' => null, 'max_refund_amount' => null, 'max_credit_amount' => null, 'allow_no_receipt_refund' => true];
        }
        $row = ApprovalLimit::withoutGlobalScopes()->where('store_id', $storeId)->where('role', $user->role)->first();
        $limit = $row?->only(['max_discount_percent', 'max_refund_amount', 'max_credit_amount', 'allow_no_receipt_refund'])
            ?? (self::RECOMMENDED[$user->role] ?? ['max_discount_percent' => 0, 'max_refund_amount' => 0, 'max_credit_amount' => 0, 'allow_no_receipt_refund' => false]);

        return [
            'max_discount_percent' => $limit['max_discount_percent'] === null ? null : (float) $limit['max_discount_percent'],
            'max_refund_amount' => $limit['max_refund_amount'] === null ? null : (float) $limit['max_refund_amount'],
            'max_credit_amount' => $limit['max_credit_amount'] === null ? null : (float) $limit['max_credit_amount'],
            'allow_no_receipt_refund' => (bool) $limit['allow_no_receipt_refund'],
        ];
    }

    /**
     * Discount of each line against the catalogue price (barcode final price, else product
     * selling price/MRP). Covers both an explicit line discount and a lowered unit price.
     * A customer's special price (CustomerPrice::priceMap) replaces the catalogue price: selling at it is no discount.
     *
     * @return array{max_percent: float, lines: array<int, array<string, mixed>>}
     */
    public function basketDiscount(array $items, Collection $products, Collection $barcodes, ?Collection $customerPrices = null, bool $pricesIncludeTax = false): array
    {
        $lines = [];
        $max = 0.0;
        foreach ($items as $index => $item) {
            $product = $products->get($item['productId'] ?? null);
            $barcode = ! empty($item['barcodeId']) ? $barcodes->get($item['barcodeId']) : null;
            // First positive price: decimal columns arrive as strings, and "0.00" is truthy in PHP.
            $reference = (float) (collect([$barcode?->final_price, $barcode?->selling_price, $product?->selling_price, $product?->mrp])
                ->first(fn ($price) => (float) $price > 0) ?? 0);
            if ($customerPrices && $customerPrices->isNotEmpty() && ($special = CustomerPrice::lookup($customerPrices, (int) ($item['productId'] ?? 0), (int) ($item['variantId'] ?? 0) ?: null)) !== null) {
                $reference = $special;
            }
            $qty = max(0.0001, (float) ($item['qty'] ?? 0));
            $effective = ((float) ($item['price'] ?? 0) * $qty - (float) ($item['discount'] ?? 0)) / $qty;
            $percent = $reference > 0 ? max(0, round((1 - $effective / $reference) * 100, 2)) : 0.0;
            // Leaving the tax out, or saying the price already has it, gives money away too: what the customer pays is
            // compared with what the product's own tax makes them pay. Only checked when the caller loaded the taxes.
            if ($reference > 0 && $product?->relationLoaded('tax') && isset($item['tax'])) {
                // The lowest of the product's own rates: a slab rate can differ between the label's and the product's price.
                $own = $pricesIncludeTax ? 1 : (collect([$product->salesTax, $product->tax])->filter()
                    ->flatMap(fn ($tax) => $tax->sales_price_includes_tax ? [1] : [1 + $tax->rateForPrice($effective) / 100, 1 + $tax->rateForPrice((float) $product->selling_price) / 100])
                    ->min() ?? 1);
                $billed = $pricesIncludeTax || filter_var($item['taxInclusive'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 1 + (float) $item['tax'] / 100;
                $percent = max($percent, round((1 - ($effective * $billed) / ($reference * $own)) * 100, 2));
            }
            $max = max($max, $percent);
            if ($percent > 0) {
                $lines[] = ['index' => $index, 'product' => $product?->name, 'reference_price' => round($reference, 2), 'unit_price' => round($effective, 2), 'qty' => $qty, 'discount_percent' => $percent];
            }
        }

        return ['max_percent' => $max, 'lines' => $lines];
    }

    /** Throws APPROVAL_REQUIRED unless the requester's own limit or a valid token covers the basket. */
    public function authorizeDiscount(User $user, int $storeId, array $basket, ?string $token): ?ApprovalRequest
    {
        if (! $this->enabled($storeId) || $basket['max_percent'] <= 0) {
            return null;
        }
        $limit = $this->limitFor($user, $storeId)['max_discount_percent'];
        if ($limit === null || $basket['max_percent'] <= $limit + 0.001) {
            return null;
        }

        return $this->approved($token, $storeId, 'pos_discount', $user, [
            'requested_percent' => $basket['max_percent'], 'your_limit_percent' => $limit, 'lines' => $basket['lines'],
        ], fn (ApprovalRequest $approval) => (float) $approval->approved_percent + 0.001 >= $basket['max_percent'],
            'The approved discount is lower than this bill. Request approval again.');
    }

    public function authorizeRefund(User $user, int $storeId, float $amount, bool $withoutReceipt, ?string $token): ?ApprovalRequest
    {
        if (! $this->enabled($storeId) || $amount <= 0) {
            return null;
        }
        $limit = $this->limitFor($user, $storeId);
        $overAmount = $limit['max_refund_amount'] !== null && $amount > $limit['max_refund_amount'] + 0.001;
        $receiptRule = $withoutReceipt && ! $limit['allow_no_receipt_refund'];
        if (! $overAmount && ! $receiptRule) {
            return null;
        }

        return $this->approved($token, $storeId, 'pos_refund', $user, [
            'amount' => round($amount, 2), 'your_limit_amount' => $limit['max_refund_amount'], 'without_receipt' => $withoutReceipt,
        ], fn (ApprovalRequest $approval) => (float) $approval->amount + 0.001 >= $amount,
            'The approved refund is lower than this return. Request approval again.');
    }

    /** A credit sale puts $amount on the customer's account; above the user's credit limit it needs an approval. */
    public function authorizeCredit(User $user, int $storeId, float $amount, ?string $token): ?ApprovalRequest
    {
        if (! $this->enabled($storeId) || $amount <= 0) {
            return null;
        }
        $limit = $this->limitFor($user, $storeId)['max_credit_amount'];
        if ($limit === null || $amount <= $limit + 0.001) {
            return null;
        }

        return $this->approved($token, $storeId, 'pos_credit', $user, ['amount' => round($amount, 2), 'your_limit_amount' => $limit],
            fn (ApprovalRequest $approval) => (float) $approval->amount + 0.001 >= $amount,
            'The approved credit is lower than this bill. Request approval again.');
    }

    /**
     * Sales > Delivery: handing a bill over with items missing. A supervisor or above decides on their own; anyone
     * else needs a supervisor's approval (PIN or request), whether or not approval limits are switched on.
     */
    public function authorizeDeliveryShort(User $user, int $storeId, float $shortUnits, array $details, ?string $token): ?ApprovalRequest
    {
        if ($shortUnits <= 0 || in_array($user->role, self::APPROVER_ROLES, true)) {
            return null;
        }

        return $this->approved($token, $storeId, 'delivery_short', $user, ['short_units' => round($shortUnits, 3), ...$details]);
    }

    /**
     * Sales > Bill Reprint: a cashier reprinting a document from an earlier day. A supervisor or above reprints on
     * their own; anyone else needs a supervisor's approval (PIN or request).
     */
    public function authorizeReprint(User $user, int $storeId, array $details, ?string $token): ?ApprovalRequest
    {
        if (in_array($user->role, self::APPROVER_ROLES, true)) {
            return null;
        }

        return $this->approved($token, $storeId, 'bill_reprint', $user, $details);
    }

    /**
     * POS: redeeming a customer's loyalty points when no OTP can be sent to them. A supervisor or above redeems on
     * their own; anyone else needs a supervisor's approval (PIN or request).
     */
    public function authorizeLoyaltyRedeem(User $user, int $storeId, array $details, ?string $token): ?ApprovalRequest
    {
        if (in_array($user->role, self::APPROVER_ROLES, true)) {
            return null;
        }

        return $this->approved($token, $storeId, 'loyalty_redeem', $user, $details);
    }

    /** Whether $approver may approve this request on their own authority. */
    public function canDecide(User $approver, ApprovalRequest $request): bool
    {
        if ((int) $approver->id === (int) $request->requested_by || ! $approver->is_active) {
            return false;
        }
        if (! in_array($approver->role, self::APPROVER_ROLES, true)) {
            return false;
        }
        $limit = $this->limitFor($approver, (int) $request->store_id);

        return match ($request->action) {
            'pos_discount' => $limit['max_discount_percent'] === null || (float) $request->requested_percent <= $limit['max_discount_percent'] + 0.001,
            'pos_credit' => $limit['max_credit_amount'] === null || (float) $request->amount <= $limit['max_credit_amount'] + 0.001,
            'delivery_short', 'bill_reprint', 'loyalty_redeem' => true,
            default => ($limit['max_refund_amount'] === null || (float) $request->amount <= $limit['max_refund_amount'] + 0.001)
                && (! ($request->payload['without_receipt'] ?? false) || $limit['allow_no_receipt_refund']),
        };
    }

    public function createRequest(User $user, int $storeId, string $action, array $data, string $channel = 'remote'): ApprovalRequest
    {
        return ApprovalRequest::create([
            'store_id' => $storeId, 'action' => $action, 'status' => 'pending', 'channel' => $channel, 'requested_by' => $user->id,
            'requested_percent' => $action === 'pos_discount' ? round((float) ($data['requested_percent'] ?? 0), 2) : null,
            'amount' => isset($data['amount']) ? round((float) $data['amount'], 2) : null,
            'reason_code' => $data['reason_code'] ?? null, 'note' => $data['note'] ?? null,
            'payload' => $data['payload'] ?? null, 'expires_at' => now()->addMinutes(self::PENDING_TTL_MINUTES),
        ]);
    }

    /** Records the approver's decision; the requester collects the token separately (issueToken). */
    public function approve(ApprovalRequest $request, User $approver, ?float $approvedPercent = null, ?string $note = null): void
    {
        $percent = $request->action === 'pos_discount'
            ? min((float) $request->requested_percent, $approvedPercent ?? (float) $request->requested_percent)
            : null;
        $request->forceFill([
            'status' => 'approved', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => $note,
            'approved_percent' => $percent, 'expires_at' => now()->addMinutes(self::TOKEN_TTL_MINUTES),
        ])->save();
    }

    /** Plain single-use token for the requester; only its hash is stored, and re-issuing replaces it. */
    public function issueToken(ApprovalRequest $request): string
    {
        $token = Str::random(48);
        $request->forceFill(['token_hash' => hash('sha256', $token)])->save();

        return $token;
    }

    public function verifyPin(string $login, string $pin, int $storeId): ?User
    {
        $approver = User::withoutGlobalScopes()->where(fn ($q) => $q->where('username', $login)->orWhereRaw('LOWER(email) = ?', [strtolower($login)]))->first();
        // A copied approval: the PIN was checked on the server it was typed on, and is not sent along.
        if (! $approver || (! SyncApprovals::replaying() && (! $approver->approval_pin_hash || ! Hash::check($pin, $approver->approval_pin_hash)))) {
            return null;
        }
        // The approver must be able to work in this store.
        $stores = app(StoreContext::class)->available($approver)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return in_array($storeId, $stores, true) ? $approver : null;
    }

    /**
     * The approval this write needs: the one its token stands for, and it must cover the amount ($covers). A copy of a
     * write the store's other server took skips only the token: it was checked and used up there (SyncApprovals).
     */
    private function approved(?string $token, int $storeId, string $action, User $user, array $details, ?\Closure $covers = null, ?string $tooLow = null): ?ApprovalRequest
    {
        $replay = SyncApprovals::replaying();
        $approval = $replay ? $this->approvedOnOtherServer($token, $storeId, $action, $user) : $this->consumable($token, $storeId, $action, $user);
        if ($approval ? ($covers && ! $covers($approval)) : ! $replay) {
            throw new ApprovalRequiredException($action, $details, $approval ? $tooLow : null);
        }

        return $approval;
    }

    /** This server's record of an approval given on the store's other server, with who gave it; made here when it never arrived. */
    private function approvedOnOtherServer(?string $token, int $storeId, string $action, User $user): ?ApprovalRequest
    {
        $given = SyncApprovals::given($token);
        if (! $given || ($given['action'] ?? null) !== $action) {
            return null;
        }
        // The same record number on both servers, unless the request itself never got here.
        $approval = ApprovalRequest::withoutGlobalScopes()->where('store_id', $storeId)->where('action', $action)->where('requested_by', $user->id)
            ->whereNull('used_at')->lockForUpdate()->find((int) ($given['id'] ?? 0))
            ?? new ApprovalRequest(['store_id' => $storeId, 'action' => $action, 'requested_by' => $user->id]);
        $approver = ($given['approver'] ?? null) ? User::withoutGlobalScopes()->where('username', $given['approver'])->value('id') : null;
        $note = $given['decision_note'] ?? null;
        if (! $approver && ($given['approver_name'] ?? null)) {
            $note = trim($note.' Approved by '.$given['approver_name'].' on the other server.');
        }
        $approval->forceFill(['status' => 'approved', 'channel' => $given['channel'] ?? 'remote', 'decided_by' => $approver,
            'requested_percent' => $given['requested_percent'] ?? null, 'approved_percent' => $given['approved_percent'] ?? null, 'amount' => $given['amount'] ?? null,
            'reason_code' => $given['reason_code'] ?? null, 'note' => $given['note'] ?? null, 'decision_note' => $note === null ? null : mb_substr($note, 0, 500),
            'decided_at' => ($given['decided_at'] ?? null) ? Carbon::parse($given['decided_at']) : now()])->save();

        return $approval;
    }

    private function consumable(?string $token, int $storeId, string $action, User $user): ?ApprovalRequest
    {
        if (! $token) {
            return null;
        }
        $approval = ApprovalRequest::withoutGlobalScopes()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
        if (! $approval || $approval->status !== 'approved' || (int) $approval->store_id !== $storeId || $approval->action !== $action
            || (int) $approval->requested_by !== (int) $user->id || $approval->expires_at?->isPast()) {
            throw ValidationException::withMessages(['approvalToken' => 'This approval is no longer valid. Request approval again.']);
        }

        return $approval;
    }
}
