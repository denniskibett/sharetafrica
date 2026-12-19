<?php

namespace Tests\Feature\Rails;

use App\Integrations\Cloud9\Cloud9Rail;
use App\Ledger\Invariants;
use App\Ledger\Ledger;
use App\Models\Integration;
use App\Models\RailRequest;
use App\Models\RampOrder;
use App\Models\SupportCase;
use App\Models\User;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** What going live on Cloud9 needs: recording the money Sharet funds it with, the callback address, clear refusals, card disputes. */
class Cloud9GoLiveTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://sandbox-wallets.cloud9.money/api/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'rails.collect_only_for' => []]);
        $this->seed([LedgerAccountSeeder::class]);
        Integration::create(['company_id' => null, 'provider' => 'cloud9', 'enabled' => true, 'credentials' => [
            'environment' => 'sandbox', 'api_key' => 'tokenTestabc', 'payin_secret' => 'in-secret', 'payout_secret' => 'out-secret',
            'chargeback_secret' => 'cb-secret', 'wallet_id' => '9P45PP4B',
        ]]);
    }

    private function cloud9Holds(string $balance): void
    {
        Http::fake([self::BASE.'wallets/' => Http::response(['results' => [['wallet_id' => '9P45PP4B', 'currency' => 'KES', 'wallet_type' => 'MAIN', 'current_balance' => $balance]]])]);
    }

    public function test_funding_cloud9_is_recorded_from_owner_funds_and_never_beyond_what_cloud9_holds(): void
    {
        $this->cloud9Holds('50000.00');
        $ledger = app(Ledger::class);

        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '60,000'])->assertFailed();
        $this->assertSame(0, $ledger->account('1160')->fresh()->natural());

        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '50,000', '--note' => 'owner deposit'])->assertSuccessful();
        $this->assertSame(5_000_000, $ledger->account('1160')->fresh()->natural());
        $this->assertSame(5_000_000, $ledger->account('3100')->fresh()->natural());
        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '1'])->assertFailed();   // books already match Cloud9

        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '10,000', '--withdraw' => true])->assertSuccessful();
        $this->assertSame(4_000_000, $ledger->account('1160')->fresh()->natural());
        $this->artisan('ledger:fund', ['account' => '2900', 'amount' => '10'])->assertFailed();   // not a rail account
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()));
    }

    public function test_a_wallet_payout_waits_for_funding_then_leaves_from_the_funded_float(): void
    {
        $this->cloud9Holds('5000.00');
        Http::fake([
            self::BASE.'payout/payouts/quote/*' => Http::response(['charge' => '0.00', 'taxes' => '0.00']),
            self::BASE.'payout/payouts/init/' => Http::response(['id' => 'QRJ8Q7W7', 'status' => 'PENDING']),
        ]);
        $u = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $u->forceFill(['kyc_level' => 'basic'])->save();
        $orders = app(\App\Ramp\RampOrders::class);
        config(['rails.prefer_cloud9' => false]);
        $orders->refresh($orders->confirm($orders->topUp($u, '500')));   // simulator money in, so 1160 has nothing yet
        config(['rails.prefer_cloud9' => true]);

        $q = $orders->quote($u->fresh(), 'phone', ['phone' => '0722000000'], '100', null, 'wallet');
        $this->expectsFloatLow(fn () => $orders->confirm($q));

        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '5,000'])->assertSuccessful();
        $this->assertSame('paying', $orders->confirm($orders->quote($u->fresh(), 'phone', ['phone' => '0722000000'], '100', null, 'wallet'))->status);
    }

    private function expectsFloatLow(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected the payout to wait for float.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('float is low', json_encode($e->errors()));
        }
    }

    public function test_the_callback_address_can_point_at_the_live_site_and_cloud9_refusals_say_why(): void
    {
        $this->assertStringEndsWith('/rails/cloud9/callback', Cloud9Rail::callbackUrl());
        config(['rails.cloud9_callback_url' => 'https://sharet.africa/rails/cloud9/callback']);
        $this->assertSame('https://sharet.africa/rails/cloud9/callback', Cloud9Rail::callbackUrl());

        Http::fake([self::BASE.'payin/deposits/init/' => Http::response(['callback_url' => ['The callback URL must be a public address.']], 400)]);
        $req = RailRequest::create(['rail' => 'cloud9', 'kind' => 'collect', 'reference' => 'r-1', 'amount' => 5000, 'currency' => 'KES', 'party' => '254712345678', 'status' => 'pending', 'meta' => []]);
        $r = app(Cloud9Rail::class)->collect($req);
        $this->assertSame('failed', $r->status);
        $this->assertStringContainsString('must be a public address', $r->message);
        Http::assertSent(fn (Request $r) => $r['callback_url'] === 'https://sharet.africa/rails/cloud9/callback');
    }

    public function test_a_card_dispute_is_kept_and_raises_a_case_without_booking_anything(): void
    {
        $u = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $req = RailRequest::create(['rail' => 'cloud9', 'kind' => 'collect', 'reference' => 'r-2', 'provider_reference' => 'DEP123', 'amount' => 100000, 'currency' => 'KES', 'party' => '254712345678', 'status' => 'succeeded', 'meta' => ['method' => 'card', 'checkout_id' => 'CHK9']]);
        $order = RampOrder::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $u->id, 'rail' => 'cloud9', 'destination_type' => 'wallet', 'destination' => ['wallet' => 'Sharet wallet'],
            'payer_phone' => '254712345678', 'funding' => 'mpesa', 'amount' => 100000, 'fee' => 0, 'excise' => 0, 'rounding' => 0, 'total' => 100000, 'currency' => 'KES', 'status' => 'paid', 'quote_expires_at' => now(), 'collect_request_id' => $req->id, 'timeline' => []]);
        $before = app(Ledger::class)->account('1160')->fresh()->natural();

        $this->postJson('/rails/cloud9/callback', ['event_type' => 'CHARGEBACK', 'chargeback_id' => 'CB1', 'checkout_id' => 'CHK9', 'status' => 'PENDING', 'amount' => '1000.00', 'total_debited' => '1015.00', 'reason' => 'fraudulent'], ['X-Cloud9-Callback-Secret' => 'wrong'])->assertStatus(401);
        $this->postJson('/rails/cloud9/callback', ['event_type' => 'CHARGEBACK', 'chargeback_id' => 'CB1', 'checkout_id' => 'CHK9', 'status' => 'PENDING', 'amount' => '1000.00', 'total_debited' => '1015.00', 'reason' => 'fraudulent'], ['X-Cloud9-Callback-Secret' => 'cb-secret'])->assertOk();
        $this->postJson('/rails/cloud9/callback', ['event_type' => 'CHARGEBACK', 'chargeback_id' => 'CB1', 'checkout_id' => 'CHK9', 'status' => 'PENDING', 'amount' => '1000.00', 'total_debited' => '1015.00', 'reason' => 'fraudulent'], ['X-Cloud9-Callback-Secret' => 'cb-secret'])->assertOk();

        $this->assertSame(1, SupportCase::where('ramp_order_id', $order->id)->where('reason', 'CARD_CHARGEBACK')->count());
        $this->assertCount(2, $req->fresh()->meta['chargebacks']);
        $this->assertSame($before, app(Ledger::class)->account('1160')->fresh()->natural());
    }

    public function test_the_wallet_watch_warns_on_low_float_and_alerts_only_on_a_gap_seen_twice(): void
    {
        config(['rails.cloud9_low_float' => 1_000_000]);
        $this->cloud9Holds('50000.00');
        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '50,000'])->assertSuccessful();

        $this->artisan('cloud9:watch')->assertSuccessful();
        $this->assertTrue(\Cache::get('cloud9:watch')['ok']);
        $this->assertSame(0, \Cache::get('cloud9:watch')['gap']);

        // Cloud9 took KES 300 the books don't know about yet: a warning first, an alert only if it's still there
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->cloud9Holds('49700.00');
        $this->artisan('cloud9:watch')->assertSuccessful();
        $this->assertFalse(\Cache::get('cloud9:watch')['gap_confirmed']);
        $this->artisan('cloud9:watch')->assertFailed();
        $this->assertTrue(\Cache::get('cloud9:watch')['gap_confirmed']);

        config(['rails.cloud9_low_float' => 6_000_000]);
        $this->artisan('cloud9:watch');
        $this->assertTrue(\Cache::get('cloud9:watch')['low']);

        $admin = User::factory()->create();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->get('/admin/rails')->assertOk()->assertSee('Wallet watch')->assertSee('Float is low')->assertSee('CHARGEBACK saved');
    }

    public function test_a_payout_stuck_at_cloud9_is_checked_less_often_and_never_resent(): void
    {
        Http::fake([self::BASE.'payout/payouts/STUCK1/' => Http::response(['id' => 'STUCK1', 'status' => 'PENDING'])]);
        $u = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $req = RailRequest::create(['rail' => 'cloud9', 'kind' => 'payout', 'reference' => 'r-3', 'provider_reference' => 'STUCK1', 'amount' => 10000, 'currency' => 'KES', 'party' => '254722000000', 'status' => 'pending', 'meta' => []]);
        $order = RampOrder::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $u->id, 'rail' => 'cloud9', 'destination_type' => 'phone', 'destination' => ['phone' => '254722000000'],
            'payer_phone' => '254712345678', 'funding' => 'wallet', 'amount' => 10000, 'fee' => 0, 'excise' => 0, 'rounding' => 0, 'total' => 10000, 'currency' => 'KES', 'status' => 'paying', 'quote_expires_at' => now(), 'payout_request_id' => $req->id, 'timeline' => []]);
        $this->travel(2)->minutes();
        $orders = app(\App\Ramp\RampOrders::class);

        for ($i = 0; $i < 10; $i++) {
            $orders->refresh($order);
            $this->travel(1)->minutes();
        }
        $this->assertSame(10, $req->fresh()->checks);
        $orders->refresh($order);                // 10 checks done: the 11th waits 1 more minute
        $this->assertSame(11, $req->fresh()->checks);
        $orders->refresh($order);
        $this->assertSame(11, $req->fresh()->checks);
        $this->travel(3)->minutes();
        $orders->refresh($order);
        $this->assertSame(12, $req->fresh()->checks);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'payouts/init'));
    }

    public function test_payment_webhooks_still_land_while_the_site_is_in_maintenance(): void
    {
        $this->artisan('down');
        try {
            $this->get('/login')->assertStatus(503);
            $this->postJson('/rails/cloud9/callback', ['event_type' => 'PAYOUT', 'id' => 'NOPE'], ['X-Cloud9-Callback-Secret' => 'out-secret'])->assertOk();
        } finally {
            $this->artisan('up');
        }
    }

    public function test_staff_record_money_put_into_cloud9_from_the_payment_rails_page(): void
    {
        $this->cloud9Holds('20000.00');
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->artisan('cloud9:watch');
        // the gap is never filled in for you, and recording while there is one needs "this is Sharet's own money, not a customer's"
        $this->get('/admin/rails')->assertOk()->assertSee('Record money put into Cloud9')->assertSee('9P45PP4B')
            ->assertDontSee('value="20000.00"', false)->assertSee('not a customer');
        $this->post('/admin/rails/fund', ['amount' => '20000', 'note' => 'From my Cloud9 wallet'])->assertSessionHasErrors('own_money');
        $this->assertSame(0, app(Ledger::class)->account('1160')->fresh()->natural());

        $this->post('/admin/rails/fund', ['amount' => '25000', 'note' => 'From my Cloud9 wallet', 'own_money' => '1'])->assertSessionHasErrors('amount');
        $this->post('/admin/rails/fund', ['amount' => '20000', 'note' => 'From my Cloud9 wallet', 'own_money' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(2_000_000, app(Ledger::class)->account('1160')->fresh()->natural());
        $this->assertSame(0, \Cache::get('cloud9:watch')['gap']);
    }

    public function test_cards_saved_under_another_app_key_open_and_ask_for_their_keys_again(): void
    {
        \DB::table('integrations')->insert(['provider' => 'kenyasms', 'company_id' => null, 'enabled' => true, 'credentials' => (new \Illuminate\Encryption\Encrypter(random_bytes(32), 'aes-256-cbc'))->encrypt(json_encode(['api_key' => 'x']), false),
            'created_at' => now(), 'updated_at' => now()]);
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $res = $this->actingAs($admin)->getJson('/integrations')->assertOk();
        $card = collect($res->json('providers'))->firstWhere('key', 'kenyasms');
        $this->assertStringContainsString('saved on another server', $card['last_test_message']);
        $this->assertNull(\App\Services\Integrations::credentials('kenyasms'));
    }

    public function test_on_live_the_page_offers_only_read_only_checks(): void
    {
        $row = Integration::where('provider', 'cloud9')->first();
        $row->credentials = ['environment' => 'live'] + $row->credentials;
        $row->save();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->get('/admin/rails')->assertOk()->assertSee('Live checks')->assertDontSee('M-PESA prompt · KES 20')->assertDontSee('Send · KES 10');
        $this->post('/admin/rails/test', ['check' => 'payout'])->assertSessionHasErrors('check');
        Http::fake(['https://wallets.cloud9.money/api/v1/payout/payouts/ABC/' => Http::response(['id' => 'ABC', 'status' => 'SUCCESS'])]);
        $this->post('/admin/rails/test', ['check' => 'status', 'kind' => 'payout', 'id' => 'ABC'])->assertSessionHasNoErrors();
    }

    public function test_customers_get_sharet_and_network_references_and_never_the_rail_id(): void
    {
        Integration::create(['company_id' => null, 'provider' => 'kenyasms', 'enabled' => true,
            'credentials' => ['api_url' => 'https://kenyasms.com/api/v1', 'api_key' => 'ks', 'sender_id' => 'SHARETENT']]);
        Http::fake(['kenyasms.com/*' => Http::response(['success' => true])]);
        $u = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $make = function (string $receipt, string $railId, ?string $network) use ($u) {
            $req = RailRequest::create(['rail' => 'cloud9', 'kind' => 'payout', 'reference' => 'r-'.$railId, 'provider_reference' => $railId, 'receipt' => $receipt,
                'amount' => 10000, 'currency' => 'KES', 'party' => '254722000000', 'status' => 'succeeded', 'meta' => array_filter(['network' => $network])]);

            return RampOrder::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $u->id, 'rail' => 'cloud9', 'destination_type' => 'phone', 'destination' => ['phone' => '254722000000'],
                'payer_phone' => '254712345678', 'funding' => 'wallet', 'amount' => 10000, 'fee' => 0, 'excise' => 0, 'rounding' => 0, 'total' => 10000, 'currency' => 'KES', 'status' => 'paid',
                'quote_expires_at' => now(), 'payout_request_id' => $req->id, 'timeline' => []]);
        };

        // M-PESA gave its receipt: the SMS carries Sharet's reference and M-PESA's, never Cloud9's id
        $o = $make('NLJ7RT61SV', 'QRJ8Q7W7', 'M-PESA');
        \App\Support\CustomerMessages::order($o);
        Http::assertSent(fn (Request $r) => str_contains($r['message'], "Ref: ".$o->sharetReference()."\nM-PESA: NLJ7RT61SV") && ! str_contains($r['message'], 'QRJ8Q7W7'));
        $this->assertSame('NLJ7RT61SV', $o->reference());

        // No network receipt (the rail's id stood in): only Sharet's reference goes out
        $o2 = $make('6MJLDYW8', '6MJLDYW8', null);
        \App\Support\CustomerMessages::order($o2);
        Http::assertSent(fn (Request $r) => str_contains($r['message'], 'Ref: '.$o2->sharetReference()) && ! str_contains($r['message'], '6MJLDYW8'));
        $this->assertSame($o2->sharetReference(), $o2->reference());
        $this->assertNull($o2->networkReference());
    }

    public function test_personal_wallets_can_run_on_the_paybill_while_businesses_stay_on_cloud9(): void
    {
        $rails = app(\App\Integrations\Rails::class);
        $person = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $co = \App\Models\Company::create(['name' => 'Kamau Logistics Ltd', 'status' => true]);
        $shop = $co->walletUser();

        // Only the personal routes are switched to the paybill: businesses keep the default (Cloud9), never the personal route
        foreach (['collect', 'payout_phone', 'payout_b2b', 'payout_bank'] as $m) {
            \App\Models\RailRoute::create(['movement' => $m, 'rail' => 'daraja', 'fallback' => 'cloud9', 'audience' => 'everyone']);
        }
        $this->assertSame(['daraja', 'daraja', 'daraja'], [$rails->collecting($person), $rails->paying($person, 'phone'), $rails->paying($person, 'bank')]);
        $this->assertSame(['cloud9', 'cloud9', 'cloud9'], [$rails->collecting($shop), $rails->paying($shop, 'phone'), $rails->paying($shop, 'paybill')]);

        // A business route of its own wins for business money in
        \App\Models\RailRoute::create(['movement' => 'collect_business', 'rail' => 'simulator', 'audience' => 'everyone']);
        $this->assertSame('simulator', $rails->collecting($shop));
        $this->assertSame('daraja', $rails->collecting($person));

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->get('/admin/rails')->assertOk()->assertSee('Personal money in')->assertSee('Business money in');
    }

    private function paybill(bool $canPayOut = true): void
    {
        Integration::create(['company_id' => null, 'provider' => 'mpesa_sandbox', 'enabled' => true, 'credentials' => array_filter([
            'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'shortcode' => '174379', 'passkey' => 'pk',
            'initiator_name' => $canPayOut ? 'testapi' : null, 'security_credential' => $canPayOut ? 'cred' : null,
        ])]);
    }

    public function test_moves_inside_a_rail_and_owner_withdrawals_book_the_charge_they_cost(): void
    {
        $this->cloud9Holds('20000.00');
        $ledger = app(Ledger::class);
        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '20,000'])->assertSuccessful();

        // The paybill's working → utility account, M-PESA charged 33: in the ledger, not flagged
        $this->artisan('ledger:float', ['from' => '1110', 'to' => '1120', 'amount' => '5,000', '--charge' => '33'])->assertSuccessful();
        $this->assertSame([-503_300, 500_000, 3_300], [$ledger->account('1110')->fresh()->natural(), $ledger->account('1120')->fresh()->natural(), $ledger->account('5100')->fresh()->natural()]);

        // Owner takes 1,000 back out to their own wallet, Cloud9 charged 15
        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '1,000', '--withdraw' => true, '--charge' => '15'])->assertSuccessful();
        $this->assertSame(2_000_000 - 101_500, $ledger->account('1160')->fresh()->natural());
        $this->assertSame(1_500, $ledger->account('5130')->fresh()->natural());
        $this->artisan('ledger:float', ['from' => '1110', 'to' => '1110', 'amount' => '1'])->assertFailed();
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()));
    }

    public function test_moves_between_rails_made_outside_sharet_are_refused_without_a_reason_and_logged_never_booked(): void
    {
        $this->cloud9Holds('20000.00');
        $ledger = app(Ledger::class);
        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '20,000'])->assertSuccessful();
        $journals = \App\Models\LedgerJournal::count();

        $this->artisan('ledger:float', ['from' => '1160', 'to' => '1120', 'amount' => '5,000'])->assertFailed();
        $this->artisan('ledger:float', ['from' => '1160', 'to' => '1120', 'amount' => '5,000', '--reason' => 'short'])->assertFailed();
        $this->artisan('ledger:float', ['from' => '1160', 'to' => '1120', 'amount' => '5,000', '--charge' => '57', '--reason' => 'Paybill float for personal payouts', '--note' => 'C9 ref X'])->assertSuccessful();

        // Nothing in the ledger
        $this->assertSame($journals, \App\Models\LedgerJournal::count());
        $this->assertSame([2_000_000, 0], [$ledger->account('1160')->fresh()->natural(), $ledger->account('1120')->fresh()->natural()]);
        // Logged and flagged; each rail's float counts it
        $m = \App\Models\RailOutsideMove::sole();
        $this->assertSame(['outside_sharet', '1160', '1120', 500_000, 5_700], [$m->flag, $m->from_account, $m->to_account, $m->amount, $m->charge]);
        $this->assertSame([2_000_000 - 505_700, 500_000], [\App\Integrations\RailFloat::booked('1160'), \App\Integrations\RailFloat::booked('1120')]);
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()));

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->get('/admin/rails')->assertOk()->assertSee('Outside Sharet')->assertSee('Paybill float for personal payouts');
    }

    public function test_cloud9s_live_balance_decides_whether_a_payout_can_go(): void
    {
        $u = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $u->forceFill(['kyc_level' => 'basic'])->save();
        $orders = app(\App\Ramp\RampOrders::class);
        config(['rails.prefer_cloud9' => false]);
        $orders->refresh($orders->confirm($orders->topUp($u, '3000')));   // simulator money in: the books show nothing on 1160
        config(['rails.prefer_cloud9' => true]);
        Http::fake([
            self::BASE.'wallets/' => Http::response(['results' => [['wallet_id' => '9P45PP4B', 'currency' => 'KES', 'wallet_type' => 'MAIN', 'current_balance' => '2000.00', 'available_balance' => '2000.00']]]),
            self::BASE.'payout/payouts/quote/*' => Http::response(['charge' => '0.00', 'taxes' => '0.00']),
            self::BASE.'payout/payouts/init/' => Http::response(['id' => 'LIVE1', 'status' => 'PENDING']),
        ]);
        // Cloud9 holds 2,000 (money moved on its dashboard, never booked): the payout goes
        $this->assertSame('paying', $orders->confirm($orders->quote($u->fresh(), 'phone', ['phone' => '0722000000'], '300', null, 'wallet'))->status);
        $this->assertSame(200_000 - 30_000, \App\Integrations\RailFloat::available('cloud9'));
        // More than Cloud9 holds less what is in flight: refused, nothing taken
        $this->expectsFloatLow(fn () => $orders->confirm($orders->quote($u->fresh(), 'phone', ['phone' => '0722000000'], '1,800', null, 'wallet')));
    }

    public function test_the_paybill_backs_cloud9_up_resends_a_failed_payout_once_and_the_sys_admin_can_switch_it_off(): void
    {
        $rails = app(\App\Integrations\Rails::class);
        $u = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $collect = RailRequest::create(['rail' => 'cloud9', 'kind' => 'collect', 'reference' => 'r-c', 'amount' => 5000, 'currency' => 'KES', 'party' => '254712345678', 'status' => 'failed', 'meta' => []]);
        $out = RailRequest::create(['rail' => 'cloud9', 'kind' => 'payout', 'reference' => 'r-o', 'amount' => 5000, 'currency' => 'KES', 'party' => '254712345678', 'status' => 'failed', 'meta' => ['destination_type' => 'phone']]);

        $this->paybill(canPayOut: false);
        $this->assertSame('daraja', $rails->fallbackFor($collect, $u));   // money in: on by default, and ready
        $this->assertNull($rails->fallbackFor($out, $u));                 // money out: off by default (and no credential yet)
        Integration::where('provider', 'mpesa_sandbox')->delete();
        $this->paybill();
        $this->assertNull($rails->fallbackFor($out, $u));                 // still off until the sys admin switches it on
        $s = \App\Models\System::settings();
        $s->forceFill(['settings' => array_merge($s->settings ?? [], ['rails' => ['backup_out' => true]])])->save();
        $this->assertSame('daraja', $rails->fallbackFor($out, $u));

        // Cloud9 accepted a payout and failed it for good: sent once from the paybill, not refunded
        $this->cloud9Holds('5000.00');
        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '5,000'])->assertSuccessful();
        \DB::table('ledger_accounts')->where('code', '1120')->exists() || app(Ledger::class)->account('1120');
        \App\Models\RailOutsideMove::create(['from_account' => '1160', 'to_account' => '1120', 'amount' => 300_000, 'reason' => 'Paybill float for the test']);
        $u->forceFill(['kyc_level' => 'basic'])->save();
        $orders = app(\App\Ramp\RampOrders::class);
        config(['rails.prefer_cloud9' => false]);
        $orders->refresh($orders->confirm($orders->topUp($u, '1000')));
        config(['rails.prefer_cloud9' => true]);
        Http::fake([
            self::BASE.'payout/payouts/quote/*' => Http::response(['charge' => '0.00', 'taxes' => '0.00']),
            self::BASE.'payout/payouts/init/' => Http::response(['id' => 'C9X', 'status' => 'PENDING']),
            self::BASE.'payout/payouts/C9X/' => Http::response(['id' => 'C9X', 'status' => 'FAILED', 'message' => 'Receiver not reachable']),
            'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 't', 'expires_in' => 3599]),
            'sandbox.safaricom.co.ke/mpesa/b2c/*' => Http::response(['ConversationID' => 'AG_1', 'OriginatorConversationID' => 'OC_1', 'ResponseCode' => '0']),
        ]);
        $o = $orders->confirm($orders->quote($u->fresh(), 'phone', ['phone' => '0722000000'], '300', null, 'wallet'));
        $this->travel(2)->minutes();
        $o = $orders->refresh($o);
        $again = RailRequest::find($o->payout_request_id);
        $this->assertSame(['paying', 'daraja', 'cloud9'], [$o->status, $again->rail, $again->meta['resent_from']]);
        $this->assertStringEndsWith(':again', $again->reference);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'b2c')));
        $this->assertStringNotContainsStringIgnoringCase('cloud9', json_encode($o->timeline));

        // Switched off by the sys admin (password, reason): no backup any more
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/admin/rails')->assertOk()->assertSee("Cloud9's backup · Money in", false)->assertSee("Cloud9's backup · Money out", false);
        $this->post('/admin/rails/backup', ['direction' => 'in', 'state' => 'off', 'reason' => 'short'])->assertSessionHasErrors('reason');
        $this->post('/admin/rails/backup', ['direction' => 'in', 'state' => 'off', 'reason' => 'Paybill settlement not sorted yet'])->assertSessionHasNoErrors();
        $this->assertFalse(\App\Integrations\Rails::backupOn('in'));
        $this->assertNull($rails->fallbackFor($collect, $u));
        $this->get('/admin/rails')->assertSee('Paybill settlement not sorted yet');
    }

    public function test_owner_funds_that_were_one_persons_money_move_to_their_wallet_once_with_full_metadata(): void
    {
        $this->cloud9Holds('6005.00');
        $dennis = User::factory()->create(['phone' => '0717492048', 'name' => 'Dennis Kibet']);
        $dennis->forceFill(['handle' => 'dennis.kibet'])->save();
        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '5', '--note' => 'Opening balance'])->assertSuccessful();
        $this->artisan('ledger:fund', ['account' => '1160', 'amount' => '6,000', '--note' => 'From denniskibett Cloud9 wallet'])->assertSuccessful();
        [$j1, $j2] = \App\Models\LedgerJournal::where('type', 'owner_funding')->orderBy('id')->pluck('id')->all();
        $this->assertSame('9P45PP4B', \App\Models\LedgerJournal::find($j2)->meta['cloud9']['wallet_id']);   // funding keeps Cloud9's state too

        $this->artisan('ledger:fund-to-wallet', ['wallet' => '@dennis.kibet', 'amount' => '6,005', '--from-journal' => [$j1, $j2], '--reason' => 'short', '--requested-by' => 'Dennis'])->assertFailed();
        $this->artisan('ledger:fund-to-wallet', ['wallet' => '@dennis.kibet', 'amount' => '7,000', '--from-journal' => [$j1, $j2], '--reason' => 'Sent from his own Cloud9 wallet', '--requested-by' => 'Dennis Kibet'])->assertFailed();
        $this->artisan('ledger:fund-to-wallet', ['wallet' => '@dennis.kibet', 'amount' => '6,005', '--from-journal' => [$j1, $j2], '--reason' => 'Sent from his own Cloud9 wallet', '--requested-by' => 'Dennis Kibet', '--refs' => 'C9 transfers'])->assertSuccessful();
        $this->artisan('ledger:fund-to-wallet', ['wallet' => '@dennis.kibet', 'amount' => '1', '--from-journal' => [$j2], '--reason' => 'Sent from his own Cloud9 wallet', '--requested-by' => 'Dennis Kibet'])->assertFailed();   // once

        $this->assertSame(600_500, app(\App\Ramp\RampOrders::class)->walletBalance($dennis));
        $this->assertSame(0, app(Ledger::class)->account('3100')->fresh()->natural());
        $j = \App\Models\LedgerJournal::where('type', 'owner_funds_to_wallet')->sole();
        foreach (['from_journals', 'from_journals_detail', 'reason', 'requested_by', 'to_handle', 'to_phone', 'via', 'server_account', 'host', 'at_utc', 'at_nairobi', 'cloud9'] as $k) {
            $this->assertArrayHasKey($k, $j->meta, $k);
        }
        $this->assertSame([$j1, $j2], $j->meta['from_journals']);
        $this->assertSame('6005.00', $j->meta['cloud9']['current_balance']);
        $this->assertSame('paid', RampOrder::where('user_id', $dennis->id)->sole()->status);
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()));
    }

    public function test_an_invite_link_records_who_invited_the_new_person(): void
    {
        $dennis = User::factory()->create(['phone' => '0717492048', 'name' => 'Dennis Kibet']);
        $dennis->forceFill(['handle' => 'dennis.kibet'])->save();
        $this->get('/j/dennis.kibet')->assertRedirect(route('register'));
        $this->assertSame($dennis->id, session('invited_by'));
        $this->assertSame('Enjoy Sharet! Invite friends: localhost/j/'.\App\Support\SmsText::inviteCode($dennis), \App\Support\SmsText::close($dennis));
        $this->assertSame("a - b * c > d 'e' \"f\"", \App\Support\SmsText::plain('a · b • c › d ’e’ “f”'));
    }
}
