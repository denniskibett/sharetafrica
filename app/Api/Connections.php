<?php

namespace App\Api;

use App\Business\Team;
use App\Models\ApiConnection;
use App\Models\ApiKey;
use App\Models\BusinessMember;
use App\Models\Company;
use App\Models\User;
use App\Support\Handle;
use App\Support\SharetId;
use App\Support\TransactionPin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Connected accounts (docs/v2/INTEGRATION.md §6).
 *  1. The platform asks for a link: POST /api/v1/connect/links ("connect" scope) with the scopes it wants.
 *  2. The person opens /connect/{token}, signs in, reads what the platform may do, and approves with their PIN.
 *  3. The platform acts for them with "Sharet-Account: SH-…", only within the approved scopes; their own limits apply.
 *  4. Either side can disconnect at any time (the person in Account › Connected apps; a business's owner or checker in
 *     Business settings).
 * A business wallet can be connected too: an owner or checker (config business.connect_roles) chooses the business on the
 * consent page; a payout connection then needs a second owner or checker (business.connect_payout_approvals) before it is
 * active, like a payout batch, unless that person is the business's only approver (approvalsNeeded()). No spending cap.
 * Owner's rule (7 Nov): connected accounts receive and send; free inside Sharet, charged outside.
 */
final class Connections
{
    public const LINK_DAYS = 7;

    public function __construct(private Webhooks $webhooks) {}

    public function createLink(ApiKey $key, User $platform, array $input): ApiConnection
    {
        $scopes = array_values(array_intersect(ApiConnection::SCOPES, (array) ($input['scopes'] ?? [])));
        if (! $scopes) {
            throw new ApiError(422, 'invalid_scopes', 'What should you be able to do?', 'Ask for "collect", "payout" or both.');
        }
        $return = $input['return_url'] ?? null;
        if ($return !== null && ! Webhooks::urlAllowed((string) $return)) {
            throw new ApiError(422, 'invalid_return_url', 'Use a public HTTPS address', 'return_url must start with https:// and can\'t point at a private network.');
        }

        return ApiConnection::create([
            'public_id' => ($key->isLive() ? 'con_' : 'con_test_').Str::lower(Str::random(20)),
            'token' => Str::random(40),
            'platform_user_id' => $platform->id, 'api_key_id' => $key->id, 'environment' => $key->environment,
            'scopes' => $scopes, 'status' => 'pending',
            'reference' => filled($input['reference'] ?? null) ? Str::limit(strip_tags((string) $input['reference']), 140, '') : null,
            'return_url' => $return,
            'expires_at' => now()->addDays(self::LINK_DAYS),
        ]);
    }

    /**
     * The person approves the link with their PIN, for their own account ($account null or "personal") or for a
     * business wallet they may connect ($account = the business's Sharet ID; see businessesFor()). A business link with
     * the payout scope waits in "awaiting_approval" until enough different people (owner or checker) have approved it.
     */
    public function approve(ApiConnection $c, User $user, ?string $pin, ?string $account = null): ApiConnection
    {
        $this->assertOpen($c);
        if ($c->status === 'awaiting_approval') {
            return $this->secondApproval($c, $user, $pin);
        }
        if ($user->is_business_wallet) {
            throw ValidationException::withMessages(['connect' => 'You can\'t connect this account to itself.']);
        }

        $company = null;
        $member = null;
        if (filled($account) && $account !== 'personal') {
            [$company, $member] = $this->businessFor($user, (string) $account);
            $holder = $company->walletUser();
        } else {
            $holder = $user;
        }
        if ($holder->is($c->platform)) {
            throw ValidationException::withMessages(['connect' => 'You can\'t connect this account to itself.']);
        }

        $needed = $company ? self::approvalsNeeded($c, $company) : 1;
        if ($company && $needed > 1 && self::otherApprovers($company, $user) < $needed - 1) {
            throw ValidationException::withMessages(['account' => 'Letting an app send money from '.$company->name.' needs '.$needed.' people: you and an owner or checker. Add one in Team first, or ask only to collect.']);
        }
        TransactionPin::check($user, $pin);

        DB::transaction(function () use ($c, $holder, $company, $needed, $user, $member) {
            if (ApiConnection::whereKey($c->id)->lockForUpdate()->value('status') !== 'pending') {
                throw ValidationException::withMessages(['connect' => 'This link has already been used or has expired. Ask for a new one.']);
            }
            $c->update([
                'account_user_id' => $holder->id, 'company_id' => $company?->id, 'approvals_needed' => $needed,
                'approvals' => [self::approval($user, $member)],
            ]);
        });

        return $needed > 1 ? $this->awaiting($c) : $this->activate($c);
    }

    public function decline(ApiConnection $c, User $user): ApiConnection
    {
        $this->assertOpen($c);
        if ($c->status === 'awaiting_approval') {
            $this->approverOf($c, $user);
            $c->update(['status' => 'declined']);

            return $c->fresh();
        }
        $c->update(['account_user_id' => $user->id, 'status' => 'declined']);

        return $c->fresh();
    }

    /**
     * Businesses this person may connect: [Company, BusinessMember] pairs where their team role is one of
     * config business.connect_roles (owner and checker). The person who registered a business is its owner.
     *
     * @return \Illuminate\Support\Collection<int, array{0: Company, 1: BusinessMember}>
     */
    public static function businessesFor(User $user): \Illuminate\Support\Collection
    {
        if ($user->is_business_wallet) {
            return collect();
        }
        if ($user->company_id && ($own = Company::find($user->company_id))) {
            Team::ensureOwner($own);
        }

        return BusinessMember::where('user_id', $user->id)->whereIn('role', self::connectRoles())
            ->with('company')->orderBy('id')->get()
            ->filter(fn (BusinessMember $m) => $m->company !== null)
            ->map(fn (BusinessMember $m) => [$m->company, $m])->values();
    }

    /** Team roles that may connect a business wallet and see or disconnect its connections (config business.connect_roles). */
    public static function connectRoles(): array
    {
        return (array) config('business.connect_roles', ['owner', 'checker']);
    }

    /** May this team member connect the business, and manage its connections in Business settings? */
    public static function mayConnect(?BusinessMember $m): bool
    {
        return $m !== null && in_array($m->role, self::connectRoles(), true);
    }

    /**
     * Approvals a link for this business needs:
     *  - collect only: one;
     *  - payout: business.connect_payout_approvals different people (two by default), each an owner or checker;
     *  - payout, but the business has only one person who could approve (a sole owner, no checker) and
     *    business.connect_single_approver_when_sole_member is on: one. Makers and viewers don't count.
     */
    public static function approvalsNeeded(ApiConnection $c, ?Company $company = null): int
    {
        if (! in_array('payout', (array) $c->scopes, true)) {
            return 1;
        }
        if ($company && self::soleApprover($company)) {
            return 1;
        }

        return max(1, (int) config('business.connect_payout_approvals', 2));
    }

    /** Is one person the business's whole approving team, and does config let them approve a payout connection alone? */
    public static function soleApprover(Company $company): bool
    {
        return (bool) config('business.connect_single_approver_when_sole_member', true) && self::approvers($company) <= 1;
    }

    /** May this person give the next approval on a business link waiting for one? Owner or checker, not already approved. */
    public static function canApproveNext(ApiConnection $c, ?User $user): bool
    {
        if (! $user || $c->status !== 'awaiting_approval' || ! $c->company_id) {
            return false;
        }
        $m = BusinessMember::where('company_id', $c->company_id)->where('user_id', $user->id)->first();

        return Team::can($m, 'approve') && ! collect($c->approvals)->contains('user_id', $user->id);
    }

    /** Either side disconnects. The platform is told (account.disconnected). */
    public function revoke(ApiConnection $c): ApiConnection
    {
        if ($c->status === 'active') {
            $c->update(['status' => 'revoked', 'revoked_at' => now()]);
            $this->webhooks->fire($c->platform, $c->environment, 'account.disconnected', self::present($c->fresh()));
        }

        return $c->fresh();
    }

    /**
     * Live money for a connected business wallet needs that business's own verification (KYB), not just the
     * platform's. Personal accounts and the platform's own wallet are checked as before.
     */
    public static function assertAccountVerified(User $account, string $what): void
    {
        if ($account->is_business_wallet && $account->company_id && ! Company::whereKey($account->company_id)->value('verified_at')) {
            throw new ApiError(403, 'business_not_verified', 'That business isn\'t verified yet', 'Live '.$what.' for '.$account->name.' need its own verified business on Sharet (registration, KRA PIN, directors, settlement account).');
        }
    }

    /** The account a request acts for when it sends "Sharet-Account": an active connection of this platform, or a 403. */
    public function forRequest(ApiKey $key, User $platform, string $header): ApiConnection
    {
        $id = SharetId::normalise($header);
        $c = $id ? ApiConnection::where('platform_user_id', $platform->id)->where('environment', $key->environment)->where('status', 'active')
            ->whereHas('account', fn ($q) => $q->where('sharet_id', $id))->with('account')->first() : null;
        if (! $c) {
            throw new ApiError(403, 'not_connected', 'That account isn\'t connected to you', 'Send a Sharet ID that approved a connect link from your business (and is still connected).');
        }

        return $c;
    }

    public static function present(ApiConnection $c): array
    {
        return [
            'id' => $c->public_id,
            'object' => 'connection',
            'environment' => $c->environment,
            'status' => $c->status,
            'scopes' => $c->scopes,
            'account' => $c->account ? [
                'sharet_id' => $c->account->sharet_id, 'handle' => '@'.Handle::for($c->account),
                'type' => $c->account->is_business_wallet ? 'business' : 'personal',
                'business_name' => $c->account->is_business_wallet ? ($c->company?->name ?? $c->account->name) : null,
            ] : null,
            'reference' => $c->reference,
            'url' => in_array($c->status, ['pending', 'awaiting_approval'], true) ? route('connect.show', $c->token) : null,
            'expires_at' => in_array($c->status, ['pending', 'awaiting_approval'], true) ? $c->expires_at->toIso8601String() : null,
            'approvals' => ['needed' => (int) ($c->approvals_needed ?: 1), 'given' => count((array) $c->approvals)],
            'approved_at' => $c->approved_at?->toIso8601String(),
            'revoked_at' => $c->revoked_at?->toIso8601String(),
        ];
    }

    private function assertOpen(ApiConnection $c): void
    {
        if (! in_array($c->status, ['pending', 'awaiting_approval'], true) || $c->expires_at->isPast()) {
            throw ValidationException::withMessages(['connect' => 'This link has already been used or has expired. Ask for a new one.']);
        }
    }

    /** The second (or later) person approves a business link with their PIN. */
    private function secondApproval(ApiConnection $c, User $user, ?string $pin): ApiConnection
    {
        $member = $this->approverOf($c, $user);
        if (collect($c->approvals)->contains('user_id', $user->id)) {
            throw ValidationException::withMessages(['connect' => 'You have approved this already. It needs a different owner or checker of the business.']);
        }
        TransactionPin::check($user, $pin);

        $done = DB::transaction(function () use ($c, $user, $member) {
            $fresh = ApiConnection::whereKey($c->id)->lockForUpdate()->first();
            if ($fresh->status !== 'awaiting_approval') {
                throw ValidationException::withMessages(['connect' => 'This link has already been used or has expired. Ask for a new one.']);
            }
            $approvals = (array) $fresh->approvals;
            $approvals[] = self::approval($user, $member);
            $fresh->update(['approvals' => $approvals]);

            return count($approvals) >= $fresh->approvals_needed;
        });

        return $done ? $this->activate($c->fresh()) : $c->fresh();
    }

    /** Owner or checker of the business this link is for, or a validation error. */
    private function approverOf(ApiConnection $c, User $user): BusinessMember
    {
        $m = BusinessMember::where('company_id', $c->company_id)->where('user_id', $user->id)->first();
        if (! Team::can($m, 'approve')) {
            throw ValidationException::withMessages(['connect' => 'Only an owner or checker of '.($c->company?->name ?? 'the business').' can approve or decline this.']);
        }

        return $m;
    }

    private function awaiting(ApiConnection $c): ApiConnection
    {
        $c->update(['status' => 'awaiting_approval']);

        return $c->fresh();
    }

    /** One live connection per platform and account: a new approval replaces the old one. The platform is told. */
    private function activate(ApiConnection $c): ApiConnection
    {
        ApiConnection::where('platform_user_id', $c->platform_user_id)->where('account_user_id', $c->account_user_id)->whereKeyNot($c->id)
            ->where('environment', $c->environment)->where('status', 'active')->update(['status' => 'revoked', 'revoked_at' => now()]);
        $c->update(['status' => 'active', 'approved_at' => now()]);
        $this->webhooks->fire($c->platform, $c->environment, 'account.connected', self::present($c->fresh()));

        return $c->fresh();
    }

    /** The business this person chose (by its Sharet ID), if they may connect it; otherwise a validation error. */
    private function businessFor(User $user, string $account): array
    {
        $id = SharetId::normalise($account);
        $match = $id ? self::businessesFor($user)->first(fn ($pair) => $pair[0]->sharet_id === $id) : null;
        if (! $match) {
            $member = $id ? BusinessMember::where('user_id', $user->id)->whereHas('company', fn ($q) => $q->where('sharet_id', $id))->exists() : false;
            throw ValidationException::withMessages(['account' => $member
                ? 'Only an owner or checker of the business can connect it. Ask one of them, or connect your personal account.'
                : 'You can connect only your own account or a business you are an owner or checker of on Sharet.']);
        }

        return $match;
    }

    /** People who could give the remaining approvals for a business: owners and checkers other than this person. */
    private static function otherApprovers(Company $company, User $user): int
    {
        return BusinessMember::where('company_id', $company->id)->where('user_id', '!=', $user->id)->whereIn('role', Team::APPROVERS)->count();
    }

    /** Everyone on the business's team who could approve: owners and checkers. */
    private static function approvers(Company $company): int
    {
        Team::ensureOwner($company);

        return BusinessMember::where('company_id', $company->id)->whereIn('role', Team::APPROVERS)->count();
    }

    private static function approval(User $user, ?BusinessMember $m): array
    {
        return ['user_id' => $user->id, 'name' => $user->name, 'role' => $m?->role, 'at' => now()->toIso8601String()];
    }
}
