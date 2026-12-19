<?php

namespace App\Console\Commands;

use App\Business\Team;
use App\Models\ApiKey;
use App\Models\BusinessMember;
use App\Models\Company;
use App\Models\MerchantTill;
use App\Models\Payee;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Support\Handle;
use Database\Seeders\LedgerAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * LOCAL ONLY. One seeded user per role (see App\Support\DevLogin::USERS), all with password "password", plus a
 * realistic personal account (balance, payments incl. a failed one, saved payees) and a verified business.
 * Refuses to run unless APP_ENV=local. Never touches real data: use a throwaway database.
 */
class DevSeedRoles extends Command
{
    protected $signature = 'dev:seed-roles';

    protected $description = 'Local only: seed one user per role, a verified business with its team, payments and payees';

    public function handle(RampOrders $orders): int
    {
        if (! app()->environment('local')) {
            $this->error('dev:seed-roles runs only when APP_ENV=local.');

            return self::FAILURE;
        }
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0]);
        $this->callSilent('db:seed', ['--class' => RolePermissionSeeder::class, '--force' => true]);
        $this->callSilent('db:seed', ['--class' => LedgerAccountSeeder::class, '--force' => true]);

        $make = function (string $email, string $name, string $role, string $phone, bool $verified = true, array $extra = []) {
            $u = User::withTrashed()->firstOrNew(['email' => $email]);
            $u->fill(['name' => $name, 'phone' => $phone, 'password' => Hash::make('password'), 'email_verified_at' => now(), 'onboarding_status' => 'active']);
            $u->fill($extra);
            $u->deleted_at = null;
            $u->save();
            if ($verified) {   // documents on file and approved, as the tests do, so refreshing the level keeps it
                \App\Support\Kyc::save($u, ['documents' => array_fill_keys(\App\Support\Kyc::VERIFY, ['path' => 'kyc/dev.jpg'])]);
                \App\Support\Kyc::decide($u, User::where('email', 'sysadmin@sharet.africa')->first() ?? $u, 'approve', null);
            } else {
                $u->forceFill(['kyc_level' => 'none'])->save();
            }
            $u->syncRoles([$role]);
            Handle::for($u);

            return $u->fresh();
        };

        $jane = $make('personal@sharet.test', 'Jane Wanjiru', 'individual', '0712345601');
        $make('waiting@sharet.test', 'Wendy Waiting', 'individual', '0712345602', false, ['onboarding_status' => 'invited', 'invited_at' => now()]);
        $owner = $make('owner@sharet.test', 'Omondi Owner', 'business', '0712345603');
        $maker = $make('maker@sharet.test', 'Mary Maker', 'business', '0712345604');
        $checker = $make('checker@sharet.test', 'Charles Checker', 'business', '0712345605');
        $viewer = $make('viewer@sharet.test', 'Vera Viewer', 'business', '0712345606');
        $shop = $make('merchant@sharet.test', 'Shiro Shopkeeper', 'merchant', '0712345607');
        $make('techie@sharet.test', 'Tendai Techie', 'techie', '0712345608');
        foreach (['support' => 'Sam Support', 'operations' => 'Olive Operations', 'admin' => 'Ada Admin', 'superadmin' => 'Sue Super'] as $k => $n) {
            $role = $k === 'superadmin' ? 'super_admin' : $k;
            $make("{$k}@sharet.test", $n, $role, '07123457'.str_pad((string) (10 + array_search($k, ['support', 'operations', 'admin', 'superadmin'])), 2, '0', STR_PAD_LEFT));
        }
        $sys = $make('sysadmin@sharet.africa', 'System Admin', 'super_admin', '0712345699');
        $sys->assignRole('admin');

        // the verified business with its whole team
        $biz = Company::firstOrCreate(['email' => 'books@kibandabakers.test'], ['name' => 'Kibanda Bakers Ltd', 'type' => 'business', 'status' => true, 'country' => 'KE', 'city' => 'Nairobi']);
        $biz->forceFill(['verified_at' => now()])->save();
        $bizWallet = $biz->walletUser();
        foreach ([[$owner, 'owner'], [$maker, 'maker'], [$checker, 'checker'], [$viewer, 'viewer']] as [$u, $role]) {
            BusinessMember::updateOrCreate(['company_id' => $biz->id, 'user_id' => $u->id], ['role' => $role, 'approval_limit' => $role === 'checker' ? 5000000 : null, 'added_by' => $owner->id]);
            $u->forceFill(['company_id' => $biz->id])->save();
        }
        // Jane owns a business too, so the switcher has something to show
        $janeBiz = Company::firstOrCreate(['email' => 'hello@wanjikucrafts.test'], ['name' => 'Wanjiku Crafts', 'type' => 'business', 'status' => true, 'country' => 'KE', 'city' => 'Nairobi']);
        $janeBiz->forceFill(['verified_at' => now()])->save();
        $janeBiz->walletUser();
        BusinessMember::updateOrCreate(['company_id' => $janeBiz->id, 'user_id' => $jane->id], ['role' => 'owner', 'added_by' => $jane->id]);

        // the merchant's shop, a till and a cashier
        $shopCo = Company::firstOrCreate(['email' => 'shop@mamashiro.test'], ['name' => 'Mama Shiro Groceries', 'type' => 'merchant', 'status' => true, 'country' => 'KE', 'city' => 'Kisumu']);
        $shopCo->forceFill(['verified_at' => now()])->save();
        $shopCo->walletUser();
        BusinessMember::updateOrCreate(['company_id' => $shopCo->id, 'user_id' => $shop->id], ['role' => 'owner', 'added_by' => $shop->id]);
        $shop->forceFill(['company_id' => $shopCo->id])->save();
        MerchantTill::firstOrCreate(['company_id' => $shopCo->id, 'number' => 1], ['cashier_name' => 'Cashier Chao', 'cashier_phone' => '0712345609', 'status' => 'active', 'pin_hash' => Hash::make('1234'), 'invited_by' => $shop->id]);

        // the developer's test key
        $techie = User::where('email', 'techie@sharet.test')->first();
        if (! ApiKey::where('user_id', $techie->id)->exists()) {
            $key = new ApiKey(['user_id' => $techie->id, 'name' => 'Local test key', 'environment' => 'test', 'scopes' => ['read', 'collect'], 'enabled' => true]);
            $plain = $key->issue();
            $key->save();
            $this->line("Techie test key (shown once): {$plain}");
        }

        // money: balances and payments
        $pay = function (User $u, string $amount, ?string $phone = null) use ($orders) {
            $o = $orders->confirm($orders->topUp($u, $amount, $phone));
            for ($i = 0; ! $o->final() && $i < 8; $i++) {
                $o = $orders->refresh($o);
            }
        };
        if ($orders->walletBalance($jane) === 0) {
            $pay($jane, '25,000');
            $orders->transfer($jane, Handle::for($owner), '1,500', 'Lunch');
            foreach ([['phone', ['phone' => '0722111222'], '1,200'], ['phone', ['phone' => '0733000000'], '500'], ['paybill', ['paybill' => '888880', 'account' => '14253647'], '2,350']] as [$t, $d, $a]) {
                try {
                    $o = $orders->confirm($orders->quote($jane, $t, $d, $a, null, 'wallet'));
                    for ($i = 0; ! $o->final() && $i < 8; $i++) {
                        $o = $orders->refresh($o);
                    }
                } catch (\Throwable $e) {
                    $this->warn("payment {$t}: ".$e->getMessage());
                }
            }
        }
        $pay($bizWallet, '120,000', '0712345603');
        $pay($shopCo->walletUser(), '18,000', '0712345607');

        foreach ([['sharet', ['handle' => Handle::for($owner)], 'Omondi', 'Family'], ['phone', ['phone' => '0722111222'], 'Mama Nakuru', 'Family'], ['paybill', ['paybill' => '888880', 'account' => '14253647'], 'KPLC prepaid', 'Utilities']] as [$t, $d, $n, $c]) {
            \App\Support\Payees::save($jane, ['type' => $t, 'destination' => $d, 'name' => $n, 'category' => $c]);
        }

        $this->info('Seeded. Password for every user is "password". Open /dev/roles (needs DEV_LOGIN=true).');

        return self::SUCCESS;
    }
}
