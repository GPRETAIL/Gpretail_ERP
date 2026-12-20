<?php

namespace App\Services\Tenancy;

use App\Models\PlatformActivation;
use App\Models\User;
use App\Services\Hr\StaffAppAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * GP Admin's "No. of Users" for the company (limits.maxUsers, refreshed on every sync).
 *
 * It counts the active users a shop creates in User Access. The logins GP Admin provisions do not count: the
 * company's admin (GP Admin's Super Admin email) and each store's admin (platform_identity "store:<id>"). Nor do hidden system logins
 * (staff app, sync). A limit of 0, or none, means no limit.
 */
class UserLimit
{
    public function limit(): ?int
    {
        $activation = PlatformActivation::current();
        $limit = (int) (($activation?->activated ? ($activation->limits['maxUsers'] ?? $activation->limits['max_users'] ?? 0) : 0));

        return $limit > 0 ? $limit : null;
    }

    public function counted(bool $activeOnly = true): Builder
    {
        $activation = PlatformActivation::current();
        $code = $activation?->company_code;
        $ownerEmail = strtolower(trim((string) $activation?->tenant_admin_email));

        return User::query()->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->when($code, fn ($q) => $q->where('platform_company_code', $code))
            ->whereNull('platform_identity')
            ->whereNotIn('role', ['super_admin', 'sync_system'])
            ->whereNotNull('store_id') // a company admin set up without a store
            // The company admin, found by GP Admin's Super Admin email: some installs gave it a store.
            ->when($ownerEmail !== '', fn ($q) => $q->whereRaw('LOWER(email) <> ?', [$ownerEmail]))
            ->where('email', 'not like', '%'.StaffAppAccess::HIDDEN_EMAIL_DOMAIN);
    }

    public function count(): int
    {
        return $this->counted()->count();
    }

    /** Refuses to switch on one more user once the company is at its limit. */
    public function assertRoomFor(?User $user = null): void
    {
        $limit = $this->limit();
        // An active user is already in the count; a provisioned admin or system login is never in it.
        if ($limit === null || ($user && ($user->is_active || ! $this->counted(false)->whereKey($user->id)->exists()))) {
            return;
        }
        $count = $this->count();
        abort_if($count >= $limit, 422, $limit === 1
            ? 'Your plan allows 1 user and it is in use. Switch off a user, or ask your Vynerix provider to raise the limit.'
            : "Your plan allows {$limit} users and all are in use. Switch off a user, or ask your Vynerix provider to raise the limit.");
    }

    public function summary(): array
    {
        return ['limit' => $this->limit(), 'count' => $this->count()];
    }
}
