<?php

namespace App\Sandbox;

use App\Http\Controllers\CompanySettingsController;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * The business sandbox: a duplicate of Sharet's tables (ledger, orders, rail requests…) in their own database
 * (connection `sandbox`, an SQLite file), where an approved business tries the real payment engine with play money.
 *
 *  - Inside Sandbox::run() the default database is the sandbox, every rail is the simulator, SMS and email go nowhere,
 *    no outside call can leave (Http::preventStrayRequests), the queue runs at once and the cache is in memory.
 *    So the very same code (RampOrders, Ledger, Pricing, AML) runs, but it can only ever see and write sandbox rows.
 *  - The business, its wallet and its people are copied in (same ids, no passwords, no KYC details) before each run;
 *    the copy's business is verified there, so live limits apply without touching the live verification.
 *  - Who may use it: a business whose full business verification (KYB) is complete and whose owner is verified, after
 *    staff approve it in Administration › Businesses (you decided, 8 Dec). The decision lives on the LIVE company
 *    (settings.sandbox) and is logged.
 *  - Test numbers: a number ending 0000 fails, 9999 answers late (config rails.simulator).
 */
final class Sandbox
{
    public const CONNECTION = 'sandbox';

    /** Test wallets every sandbox has, to try @name payments. */
    public const TEST_WALLETS = [
        900000001 => ['test.landlord', 'Test Landlord'],
        900000002 => ['test.agent', 'Test Agent'],
        900000003 => ['test.supplier', 'Test Supplier'],
    ];

    private static bool $active = false;

    public static function active(): bool
    {
        return self::$active;
    }

    // ---------------------------------------------------------------- who may use it

    /** What the business still needs before staff can approve its sandbox: [] when it is ready. */
    public static function missing(Company $company): array
    {
        $missing = [];
        $p = CompanySettingsController::progressOf($company);
        if ($p['done'] < $p['of']) {
            $missing[] = 'Business verification complete in Business settings ('.$p['done'].' of '.$p['of'].' done)';
        }
        $owners = $company->users()->where('is_business_wallet', false)->get();
        if (! $owners->contains(fn (User $u) => in_array($u->kyc_level, ['basic', 'standard'], true))) {
            $missing[] = 'The owner\'s personal verification (ID and selfies)';
        }

        return $missing;
    }

    /** none | requested | approved | revoked */
    public static function status(Company $company): string
    {
        return $company->settings['sandbox']['status'] ?? 'none';
    }

    public static function approved(Company $company): bool
    {
        return self::status($company) === 'approved';
    }

    /** The owner asks for a sandbox: it waits for staff. */
    public static function request(Company $company, User $by): void
    {
        self::record($company, ['status' => 'requested', 'requested_by' => $by->id, 'requested_at' => now()->toIso8601String()]);
    }

    /** Staff approve (only once the business is ready) or revoke. */
    public static function decide(Company $company, User $staff, string $decision, ?string $reason = null): void
    {
        if ($decision === 'approve' && ($missing = self::missing($company))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['decision' => 'Not ready: '.implode('; ', $missing).'.']);
        }
        self::record($company, ['status' => $decision === 'approve' ? 'approved' : 'revoked', 'by' => $staff->id, 'by_name' => $staff->name,
            'at' => now()->toIso8601String(), 'reason' => $reason]);
        \App\Security\Lockdown::log('staff '.($decision === 'approve' ? 'approved' : 'revoked').' a business sandbox', ['company' => $company->id, 'reason' => $reason]);
    }

    private static function record(Company $company, array $state): void
    {
        $settings = $company->settings ?? [];
        $settings['sandbox'] = $state + ($settings['sandbox'] ?? []);
        $company->forceFill(['settings' => $settings])->save();
    }

    // ---------------------------------------------------------------- running in it

    /**
     * Run $work inside the sandbox for this business: $work receives the sandbox copy of the business's wallet.
     * Never pass live models into $work: a model remembers its database, so read everything again inside.
     */
    public static function run(Company $company, \Closure $work): mixed
    {
        abort_unless(self::approved($company), 403, 'This business has no approved sandbox.');
        if (self::$active) {
            throw new \LogicException('Already in the sandbox.');
        }
        self::prepare();
        $people = $company->users()->pluck('id')->all();
        $wallet = $company->walletUser();

        self::mirror($company, $wallet, $people);   // read from live before switching: live is still the default here

        $keep = collect(['database.default', 'cache.default', 'queue.default', 'mail.default'])->mapWithKeys(fn ($k) => [$k => config($k)])->all();
        $rails = config('rails');
        $stray = Http::preventingStrayRequests();
        self::$active = true;
        try {
            config([
                'database.default' => self::CONNECTION, 'cache.default' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array',
                'rails.default' => 'simulator', 'rails.collect' => null, 'rails.payout' => null, 'rails.collect_only_for' => [],
                'rails.prefer_cloud9' => false, 'rails.collect_fallback' => null, 'rails.payout_fallback' => null,
                'rails.simulator.allow_in_production' => true, 'rails.simulator.delay' => 0, 'rails.callback_wait' => [],
            ]);
            Http::preventStrayRequests();

            return DB::connection(self::CONNECTION)->transaction(fn () => $work(User::findOrFail($wallet->id)));
        } finally {
            config($keep);
            config(['rails' => $rails]);
            Http::preventStrayRequests($stray);
            self::$active = false;
        }
    }

    /** Create and migrate the sandbox database when it is missing or behind (run by deploy: sandbox:migrate). */
    public static function prepare(): void
    {
        $path = config('database.connections.sandbox.database');
        if ($path !== ':memory:' && ! File::exists($path)) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, '');
        }
        if (! Schema::connection(self::CONNECTION)->hasTable('ledger_chain')) {
            Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]);
        }
        foreach (self::TEST_WALLETS as $id => [$handle, $name]) {
            DB::connection(self::CONNECTION)->table('users')->insertOrIgnore([
                'id' => $id, 'name' => $name, 'email' => $handle.'@sandbox.sharet.africa', 'password' => '!', 'handle' => $handle,
                'kyc_level' => 'standard', 'onboarding_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** Copy the business, its wallet and its people into the sandbox (verified there; no passwords or KYC details). */
    private static function mirror(Company $company, User $wallet, array $people): void
    {
        $live = DB::connection();   // live: called before run() switches the default
        $sandbox = DB::connection(self::CONNECTION);
        $columns = fn (string $table) => Schema::connection(self::CONNECTION)->getColumnListing($table);

        $c = (array) $live->table('companies')->where('id', $company->id)->first();
        $c['settings'] = json_encode(['mirrored_at' => now()->toIso8601String()]);
        $c['verified_at'] ??= now();
        $sandbox->table('companies')->upsert([array_intersect_key($c, array_flip($columns('companies')))], ['id']);

        $userColumns = array_flip($columns('users'));
        foreach (array_unique(array_merge($people, [$wallet->id])) as $id) {
            $u = (array) $live->table('users')->where('id', $id)->first();
            if (! $u) {
                continue;
            }
            $u = array_merge($u, ['password' => '!', 'remember_token' => null, 'kyc' => null, 'kyc_id_hash' => null]);
            if ($id === $wallet->id) {
                $u['kyc_level'] = 'business';
            }
            foreach (['two_factor_secret', 'two_factor_recovery_codes', 'pin', 'pin_hash'] as $secret) {
                array_key_exists($secret, $u) && $u[$secret] = null;
            }
            $sandbox->table('users')->upsert([array_intersect_key($u, $userColumns)], ['id']);
        }
    }
}
