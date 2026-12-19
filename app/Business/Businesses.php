<?php

namespace App\Business;

use App\Ledger\Money;
use App\Models\BusinessMember;
use App\Models\Company;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Support\Footprint;
use App\Support\Handle;
use App\Support\Kyc;
use App\Support\TransactionPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * "My businesses" (v2.29). Everyone starts with a personal account; from it a verified person adds businesses (each
 * with its own Company, its own Sharet wallet and the person as owner), switches between them (users.company_id is the
 * current one, null = Personal), and moves money between their personal wallet and a business they belong to.
 *
 *  - add()      one place for creating a business (web, app): Company + wallet + owner membership + role.
 *  - switch()   only into a business the person is a member of; logged. Everything keyed on users.company_id follows.
 *  - fundMpesa  M-PESA prompt to the owner's phone, credited to the business wallet (businesses pay money-in charges).
 *  - moveIn     personal wallet to business wallet: free, instant, PIN, same limits/AML/freeze as a wallet transfer.
 *  - moveOut    business wallet to the owner's personal wallet: owners only, PIN, verified business, and the team's
 *               approval rules (the owner's own approval limit, and nothing above the two-checker threshold).
 */
final class Businesses
{
    /** What the person picks; "merchant" is a shop (companies.type merchant), the rest are businesses. */
    public const TYPES = ['sole_proprietor' => 'Sole proprietor', 'partnership' => 'Partnership', 'limited_company' => 'Limited company', 'merchant' => 'Merchant / shop'];

    /** Roles that may put money into a business from their own wallet. A viewer only looks. */
    public const CAN_FUND = ['owner', 'maker', 'checker'];

    public function __construct(private RampOrders $orders) {}

    public static function rules(): array
    {
        return ['name' => ['required', 'string', 'min:2', 'max:160'], 'type' => ['required', 'in:'.implode(',', array_keys(self::TYPES))]];
    }

    /** Personal verification (basic) comes first: a plain reason when it is missing, null when fine. */
    public static function notVerifiedReason(User $user): ?string
    {
        if (in_array($user->kyc_level, ['basic', 'standard'], true) || Kyc::progress($user)['basic']['complete']) {
            return null;
        }

        return filled($user->phone)
            ? 'Verify your personal account first (ID photos and a selfie). Only verified account holders can add a business.'
            : 'Add your M-PESA number and verify your personal account first. Only verified account holders can add a business.';
    }

    /** Creates the business and its wallet, makes the person its owner, and switches them into it. */
    public function add(User $user, array $data, ?Request $request = null): Company
    {
        $data = validator($data, self::rules(), ['name.required' => 'Write the business name.', 'type.in' => 'Choose sole proprietor, partnership, limited company or merchant / shop.'])->validate();
        if ($reason = self::notVerifiedReason($user)) {
            throw ValidationException::withMessages(['owner' => $reason]);
        }
        $name = trim($data['name']);
        // A double tap or retried request: the same name from the same owner in the last two minutes is the same business
        $again = BusinessMember::where('user_id', $user->id)->where('role', 'owner')->where('created_at', '>=', now()->subMinutes(2))
            ->with('company')->get()->first(fn ($m) => $m->company && mb_strtolower($m->company->name) === mb_strtolower($name));
        if ($again) {
            return $again->company;
        }

        $company = DB::transaction(function () use ($user, $data, $name) {
            $shop = $data['type'] === 'merchant';
            $company = Company::create([
                'name' => $name, 'type' => $shop ? 'merchant' : 'business', 'status' => true,
                'country' => $user->country ?: 'KE', 'city' => $user->city,
                'settings' => ['kyb' => encrypt(['type' => $shop ? 'sole_proprietor' : $data['type'], 'directors' => []]), 'kyb_updated_at' => now()->toIso8601String()],
            ]);
            $company->walletUser();   // its own Sharet ID, @name and wallet
            BusinessMember::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'owner', 'added_by' => $user->id]);
            if (! $user->hasAnyRole(['merchant', 'business'])) {
                $user->assignRole('merchant');   // as Business settings always did: take payments, API keys (live money needs a verified business)
            }

            return $company;
        });
        $this->switch($user, $company->id, $request, 'added');

        return $company;
    }

    /** Memberships of this person, oldest first, with their companies. */
    public static function memberships(User $user)
    {
        if ($user->company_id && ($c = Company::find($user->company_id))) {
            Team::ensureOwner($c);   // a business registered before teams existed: its first person is the owner
        }

        return BusinessMember::where('user_id', $user->id)->with('company')->orderBy('id')->get()->filter(fn ($m) => $m->company)->values();
    }

    /** The business the person is working in now, or null for Personal. Only a business they belong to counts. */
    public static function current(User $user): ?BusinessMember
    {
        return $user->company_id ? self::memberships($user)->firstWhere('company_id', $user->company_id) : null;
    }

    /** $companyId null or 0 = Personal. Anything else must be a business the person belongs to (any role): 403 otherwise. */
    public function switch(User $user, ?int $companyId, ?Request $request = null, string $why = 'switched'): ?Company
    {
        $companyId = $companyId ?: null;
        $company = null;
        if ($companyId !== null) {
            $m = self::memberships($user)->firstWhere('company_id', $companyId);
            if (! $m) {
                Team::deny('not_a_member', 'You are not a member of that business.');
            }
            $company = $m->company;
        }
        $from = $user->company_id;
        $user->forceFill(['company_id' => $companyId])->save();
        Log::info('business.switch', ['user' => $user->id, 'from' => $from, 'to' => $companyId, 'why' => $why]);
        $request && Footprint::record($user->fresh(), $request, 'business_'.$why.':'.($companyId ?? 'personal'));

        return $company;
    }

    /** The switcher: Personal first, then every business, each with the person's role. */
    public function listing(User $user): array
    {
        $rows = self::memberships($user)->map(function (BusinessMember $m) {
            $w = $m->company->walletUser();

            return ['id' => $m->company_id, 'name' => $m->company->name, 'type' => $m->company->type, 'role' => $m->role,
                'verified' => (bool) $m->company->verified_at, 'handle' => Handle::for($w), 'sharet_id' => $w->sharet_id,
                'balance' => Money::format($this->orders->walletBalance($w)), 'current' => false];
        })->all();
        $current = $user->company_id && collect($rows)->contains('id', $user->company_id) ? (int) $user->company_id : null;
        foreach ($rows as &$r) {
            $r['current'] = $r['id'] === $current;
        }

        return ['current' => $current ? collect($rows)->firstWhere('id', $current) : null,
            'personal' => ['name' => $user->name, 'balance' => Money::format($this->orders->walletBalance($user)), 'current' => $current === null],
            'businesses' => $rows];
    }

    /** The business's own number on Sharet's paybill, where the rail has issued one (Merchant\Shop does the issuing). */
    public static function accountNumber(Company $company): ?array
    {
        try {
            return \App\Merchant\Shop::accountNumber($company);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    // ---------------------------------------------------------------- money

    /** M-PESA prompt to the person's own phone, credited to the business wallet. The business pays the money-in charges. */
    public function fundMpesa(User $user, int $companyId, string $amount): RampOrder
    {
        $m = $this->member($user, $companyId, self::CAN_FUND);
        $wallet = $m->company->walletUser();
        $this->assertVerified($m->company);
        if (! filled($user->phone)) {
            throw ValidationException::withMessages(['amount' => 'Add your M-PESA number to your profile first.']);
        }

        return $this->orders->confirm($this->orders->topUp($wallet, $amount, (string) $user->phone));
    }

    /** Personal wallet to the business wallet: free and instant. */
    public function moveIn(User $user, int $companyId, string $amount, ?string $pin, ?string $ref = null): RampOrder
    {
        $m = $this->member($user, $companyId, self::CAN_FUND);
        $this->assertVerified($m->company);
        TransactionPin::check($user, $pin);

        return $this->orders->transfer($user, Handle::for($m->company->walletUser()), $amount, 'To '.$m->company->name, null, $ref);
    }

    /** Business wallet to the owner's personal wallet, only for owners and inside the team's approval rules. */
    public function moveOut(User $user, int $companyId, string $amount, ?string $pin, ?string $ref = null): RampOrder
    {
        $m = $this->member($user, $companyId, ['owner']);
        $this->assertVerified($m->company);
        TransactionPin::check($user, $pin);
        $cents = Money::cents($amount);
        if (($limit = Team::approvalLimit($m)) !== null && $cents > $limit) {
            Team::deny('over_approval_limit', 'That is above your approval limit of KES '.Money::format($limit).'. Raise it in Team, or ask another approver.');
        }
        if ($cents > (int) config('business.two_checkers_above')) {
            Team::deny('needs_two_approvers', 'Above KES '.Money::format((int) config('business.two_checkers_above')).' two different approvers must sign. Prepare it as a payment in Business so a second approver can approve it.');
        }
        $wallet = $m->company->walletUser();

        return $this->orders->transfer($wallet, Handle::for($user), $amount, 'From '.$m->company->name, null, $ref);
    }

    private function member(User $user, int $companyId, array $roles): BusinessMember
    {
        $m = self::memberships($user)->firstWhere('company_id', $companyId);
        if (! $m) {
            Team::deny('not_a_member', 'You are not a member of that business.');
        }
        if (! in_array($m->role, $roles, true)) {
            Team::deny('not_allowed', $roles === ['owner'] ? 'Only the owner can move money out of the business to a personal wallet.' : 'Your role in this business can\'t add money to it.');
        }

        return $m;
    }

    private function assertVerified(Company $company): void
    {
        if (! $company->verified_at) {
            Team::deny('business_not_verified', 'This business isn\'t verified yet, so its wallet can\'t move money. Finish its details and documents in Business settings; Sharet checks them before its wallet opens.');
        }
    }
}
