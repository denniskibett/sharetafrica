<?php

namespace Tests\Feature\Rails;

use App\Ledger\Invariants;
use App\Ledger\Ledger;
use App\Models\Integration;
use App\Models\RailRequest;
use App\Models\RailRoute;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\RampOrders;
use Database\Seeders\LedgerAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Cloud9 as a rail behind Sharet: money in, money out, its charges on the ledger, webhooks, the switch and the fallback. */
class Cloud9RailTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://sandbox-wallets.cloud9.money/api/v1/';

    private RampOrders $orders;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'rails.collect_only_for' => []]);
        $this->seed([LedgerAccountSeeder::class]);
        $this->orders = app(RampOrders::class);
        $this->ledger = app(Ledger::class);
        Integration::create(['company_id' => null, 'provider' => 'cloud9', 'enabled' => true, 'credentials' => [
            'environment' => 'sandbox', 'api_key' => 'tokenTestabc', 'payin_secret' => 'in-secret', 'payout_secret' => 'out-secret',
        ]]);
    }

    private function route(string $movement, string $rail, ?string $fallback = null): void
    {
        RailRoute::create(['movement' => $movement, 'rail' => $rail, 'fallback' => $fallback, 'audience' => 'everyone']);
    }

    private function person(string $phone = '0712345678'): User
    {
        $u = User::factory()->create(['phone' => $phone, 'name' => 'Jane Wanjiru']);
        $u->forceFill(['kyc_level' => 'basic'])->save();

        return $u;
    }

    private function webhook(string $event, array $body, string $secret)
    {
        return $this->postJson('/rails/cloud9/callback', ['event_type' => $event] + $body, ['X-Cloud9-Callback-Secret' => $secret]);
    }

    public function test_a_personal_top_up_by_cloud9_lands_in_full_and_sees_only_sharet(): void
    {
        $this->route('collect', 'cloud9');
        $deposit = ['id' => '68MW27JX', 'provider' => 'MPESA-C2B', 'status' => 'SUCCESS', 'amount' => '100.00', 'charge' => '1.50', 'taxes' => '0.00', 'net_amount' => '98.50', 'provider_reference' => 'NLJ7RT61SV'];
        Http::fake([
            self::BASE.'payin/deposits/init/' => Http::response(['id' => '68MW27JX', 'status' => 'PENDING']),
            self::BASE.'payin/deposits/68MW27JX/' => Http::response($deposit),
        ]);
        $jane = $this->person();
        $order = $this->orders->confirm($this->orders->topUp($jane, '100'));
        $this->assertSame('collecting', $order->status);

        Http::assertSent(fn (Request $r) => $r->url() === self::BASE.'payin/deposits/init/' && $r['amount'] === 100 && $r['provider'] === 'MPESA-C2B'
            && $r['phone_number'] === '254712345678' && $r['reference'] === $order->sharetReference() && $r['narration'] === 'Sharet'
            && $r->hasHeader('Authorization', 'Bearer tokenTestabc'));

        $this->webhook('PAYIN', $deposit, 'wrong')->assertStatus(401);
        $this->assertSame('collecting', $order->fresh()->status);

        $this->webhook('PAYIN', $deposit, 'in-secret')->assertOk();
        $this->webhook('PAYIN', $deposit, 'in-secret')->assertOk();   // Cloud9 retries: booked once
        $order = $order->fresh();
        $this->assertSame('paid', $order->status);
        // A personal account gets the full amount (19 Dec): KES 100 by M-PESA, KES 100 in the wallet; Sharet pays the 1.50
        $this->assertSame(10000, $this->orders->walletBalance($jane));
        $this->assertSame([10000, 0, 10000], [$order->total, $order->fee, $order->amount]);
        $this->assertSame('+100.00', $order->present($jane)['signed']);
        $this->assertStringNotContainsString('payment charge', json_encode($order->timeline));
        $this->assertSame(9850, $this->ledger->account('1160')->fresh()->natural());
        $this->assertSame(150, (int) $this->ledger->account('5130')->fresh()->natural());
        $this->ledger->post('test:owner-buffer', 'owner_funding', [\App\Ledger\Ledger::debit($this->ledger->account('1160'), 1000), \App\Ledger\Ledger::credit($this->ledger->account('3100'), 1000)]);   // Sharet's own money covers what it paid
        // Three references: Sharet's, Cloud9's, and the network's own (the M-PESA receipt)
        $req = RailRequest::find($order->collect_request_id);
        $this->assertSame(['68MW27JX', 'NLJ7RT61SV', 'M-PESA'], [$req->provider_reference, $req->receipt, $req->meta['network']]);
        $this->assertMatchesRegularExpression('/^SH[A-Z0-9]+$/', $order->sharetReference());
        $this->assertStringNotContainsStringIgnoringCase('cloud9', json_encode($order->timeline).$order->failure);
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()), 'safeguarded money covers what customers are owed');
    }

    public function test_a_business_wallet_pays_the_money_in_charge_and_sees_only_sharet(): void
    {
        $this->route('collect', 'cloud9');
        $deposit = ['id' => '68MW27JX', 'provider' => 'MPESA-C2B', 'status' => 'SUCCESS', 'amount' => '100.00', 'charge' => '1.50', 'taxes' => '0.00', 'net_amount' => '98.50', 'provider_reference' => 'NLJ7RT61SV'];
        Http::fake([
            self::BASE.'payin/deposits/init/' => Http::response(['id' => '68MW27JX', 'status' => 'PENDING']),
            self::BASE.'payin/deposits/68MW27JX/' => Http::response($deposit),
        ]);
        $jane = $this->person();
        $jane->forceFill(['is_business_wallet' => true])->save();   // businesses still pay money-in charges (19 Dec)
        $order = $this->orders->confirm($this->orders->topUp($jane, '100'));
        $this->assertSame('collecting', $order->status);

        Http::assertSent(fn (Request $r) => $r->url() === self::BASE.'payin/deposits/init/' && $r['amount'] === 100 && $r['provider'] === 'MPESA-C2B'
            && $r['phone_number'] === '254712345678' && $r['reference'] === $order->sharetReference() && $r['narration'] === 'Sharet'
            && $r->hasHeader('Authorization', 'Bearer tokenTestabc'));

        $this->webhook('PAYIN', $deposit, 'wrong')->assertStatus(401);
        $this->assertSame('collecting', $order->fresh()->status);

        $this->webhook('PAYIN', $deposit, 'in-secret')->assertOk();
        $this->webhook('PAYIN', $deposit, 'in-secret')->assertOk();   // Cloud9 retries: booked once
        $order = $order->fresh();
        $this->assertSame('paid', $order->status);
        // The customer pays the charge: KES 100 by M-PESA, KES 98.50 in the wallet, KES 1.50 shown as the fee
        $this->assertSame(9850, $this->orders->walletBalance($jane));
        $this->assertSame([10000, 150, 9850], [$order->total, $order->fee, $order->amount]);
        $this->assertSame('+98.50', $order->present($jane)['signed']);
        $this->assertStringContainsString('payment charge 1.50', json_encode($order->timeline));
        $this->assertSame(9850, $this->ledger->account('1160')->fresh()->natural());
        $this->assertSame(0, (int) $this->ledger->account('5130')->fresh()->natural());
        // Three references: Sharet's, Cloud9's, and the network's own (the M-PESA receipt)
        $req = RailRequest::find($order->collect_request_id);
        $this->assertSame(['68MW27JX', 'NLJ7RT61SV', 'M-PESA'], [$req->provider_reference, $req->receipt, $req->meta['network']]);
        $this->assertMatchesRegularExpression('/^SH[A-Z0-9]+$/', $order->sharetReference());
        $this->assertStringNotContainsStringIgnoringCase('cloud9', json_encode($order->timeline).$order->failure);
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()), 'safeguarded money covers what customers are owed');
    }

    public function test_money_out_by_cloud9_takes_amount_plus_charge_from_the_cloud9_wallet(): void
    {
        $this->route('collect', 'cloud9');
        $this->route('payout_phone', 'cloud9');
        $in = ['id' => 'DEP1', 'status' => 'SUCCESS', 'amount' => '2000.00', 'charge' => '0.00', 'taxes' => '0.00', 'provider_reference' => 'RCPT1'];
        $out = ['id' => 'V3MWVE4N', 'status' => 'SUCCESS', 'amount' => '1500.00', 'charge' => '15.00', 'taxes' => '0.00', 'provider_reference' => 'NLK2PQ90AZ'];
        Http::fake([
            self::BASE.'payin/deposits/init/' => Http::response(['id' => 'DEP1', 'status' => 'PENDING']),
            self::BASE.'payin/deposits/DEP1/' => Http::response($in),
            self::BASE.'payout/payouts/init/' => Http::response(['id' => 'V3MWVE4N', 'status' => 'PENDING', 'charge' => '15.00']),
            self::BASE.'payout/payouts/V3MWVE4N/' => Http::response($out),
        ]);
        $jane = $this->person();
        $this->orders->confirm($this->orders->topUp($jane, '2000'));
        $this->webhook('PAYIN', $in, 'in-secret')->assertOk();

        $order = $this->orders->confirm($this->orders->quote($jane, 'phone', ['phone' => '0722333444'], '1500', null, 'wallet'));
        $this->assertSame('paying', $order->status);
        $this->assertSame('cloud9', $order->rail);
        Http::assertSent(fn (Request $r) => $r->url() === self::BASE.'payout/payouts/init/' && $r['provider'] === 'MPESA-B2C' && $r['account'] === '254722333444' && $r['amount'] === 1500);

        $this->webhook('PAYOUT', $out, 'out-secret')->assertOk();
        $order = $order->fresh();
        $this->assertSame('paid', $order->status);
        $this->assertSame(200000 - 150000 - 1500, $this->ledger->account('1160')->fresh()->natural());   // amount + Cloud9's charge left
        $this->assertSame(1500, $this->ledger->account('5130')->fresh()->natural());
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()));
    }

    public function test_the_float_hold_for_a_cloud9_payout_includes_cloud9s_charge(): void
    {
        $this->route('collect', 'cloud9');
        $this->route('payout_phone', 'cloud9');
        $in = ['id' => 'DEP1', 'status' => 'SUCCESS', 'amount' => '2000.00', 'charge' => '0.00', 'taxes' => '0.00', 'provider_reference' => 'RCPT1'];
        Http::fake([
            self::BASE.'payin/deposits/init/' => Http::response(['id' => 'DEP1', 'status' => 'PENDING']),
            self::BASE.'payin/deposits/DEP1/' => Http::response($in),
            self::BASE.'payout/payouts/quote/*' => Http::response(['charge' => '15.00', 'taxes' => '0.00']),
            self::BASE.'payout/payouts/init/' => Http::response(['id' => 'V3MWVE4N', 'status' => 'PENDING', 'charge' => '15.00']),
        ]);
        $jane = $this->person();
        $this->orders->confirm($this->orders->topUp($jane, '2000'));
        $this->webhook('PAYIN', $in, 'in-secret')->assertOk();

        $before = $this->orders->walletBalance($jane);
        // Another payout already holds KES 1,000 of the KES 2,000 float: KES 1,000 is free
        $this->ledger->hold($this->ledger->account('1160'), 100000, 'float:other', 'Payout in flight');

        // KES 990 fits the free float, but not with Cloud9's KES 15 charge on top: refused before anything moves
        try {
            $this->orders->confirm($this->orders->quote($jane, 'phone', ['phone' => '0722333444'], '990', null, 'wallet'));
            $this->fail('the payout should be refused');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('float is low', json_encode($e->errors()));
        }
        $this->assertSame($before, $this->orders->walletBalance($jane), 'nothing was taken');
        Http::assertNotSent(fn (Request $r) => $r->url() === self::BASE.'payout/payouts/init/');

        // KES 900 + KES 15 fits: the hold is the amount plus the charge
        $order = $this->orders->confirm($this->orders->quote($jane, 'phone', ['phone' => '0722333444'], '900', null, 'wallet'));
        $this->assertSame('paying', $order->status);
        $this->assertSame(90000 + 1500, \App\Models\LedgerHold::where('reference', 'float:ramp:'.$order->uuid.':payout')->value('amount'));
    }

    public function test_a_refusal_before_acceptance_falls_back_but_a_timeout_never_does(): void
    {
        $this->route('collect', 'cloud9', 'simulator');
        Http::fake([self::BASE.'payin/deposits/init/' => Http::response(['error' => 'Cloud9 deposits are paused for maintenance.'], 400)]);
        $jane = $this->person();
        $order = $this->orders->confirm($this->orders->topUp($jane, '100'));
        $req = RailRequest::find($order->collect_request_id);
        $this->assertSame('simulator', $req->rail);
        $this->assertSame('cloud9', $req->meta['fell_back_from']);
        while (! $order->final()) {
            $order = $this->orders->refresh($order);
        }
        $this->assertSame('paid', $order->status);

        // No answer at all: the request stays on Cloud9 as unknown, to be checked by id, never sent elsewhere
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $second = $this->orders->confirm($this->orders->topUp($jane, '100'));
        $req = RailRequest::find($second->collect_request_id);
        $this->assertSame(['cloud9', 'unknown'], [$req->rail, $req->status]);
    }

    public function test_cloud9_wording_never_reaches_the_customer(): void
    {
        $this->route('collect', 'cloud9');
        Http::fake([self::BASE.'payin/deposits/init/' => Http::response(['error' => 'Cloud9 limit reached for this account.'], 400)]);
        $order = $this->orders->confirm($this->orders->topUp($this->person(), '100'));
        $this->assertSame('failed', $order->status);
        $this->assertStringNotContainsStringIgnoringCase('cloud9', json_encode($order->timeline).$order->failure);
        $this->assertStringContainsString('the payment partner limit reached', $order->failure);

        $this->get('/')->assertDontSee('Cloud9')->assertDontSee('Cashia');
    }

    public function test_switching_a_rail_takes_two_people(): void
    {
        $this->seed(RolePermissionSeeder::class);
        [$maker, $checker] = [User::factory()->create(['name' => 'Amina Otieno']), User::factory()->create(['name' => 'Brian Mwangi'])];
        $maker->assignRole('super_admin');
        $checker->assignRole('super_admin');

        $this->actingAs(User::factory()->create())->get('/admin/rails')->assertForbidden();
        $this->actingAs($maker)->get('/admin/rails')->assertOk()->assertSee('Personal money out · to a phone')->assertSee(route('rails.cloud9.callback'));

        $this->post('/admin/rails/changes', ['movement' => 'payout_phone', 'rail' => 'cloud9', 'fallback' => 'cloud9', 'audience' => 'named', 'reason' => 'x'])->assertSessionHasErrors('fallback');
        $this->post('/admin/rails/changes', ['movement' => 'payout_phone', 'rail' => 'cloud9', 'audience' => 'named', 'reason' => 'Sandbox tests passed'])->assertSessionHasNoErrors();
        $change = \App\Models\RailRouteChange::firstOrFail();
        $this->assertNull(RailRoute::for('payout_phone'));

        $this->actingAs($checker)->post("/admin/rails/changes/{$change->id}/approve")->assertRedirect(route('password.confirm'));
        $this->actingAs($maker)->withSession(['auth.password_confirmed_at' => time()])->post("/admin/rails/changes/{$change->id}/approve")->assertForbidden();
        $this->actingAs($checker)->withSession(['auth.password_confirmed_at' => time()])->post("/admin/rails/changes/{$change->id}/approve")->assertRedirect();
        $this->assertSame(['cloud9', 'named', $checker->id], [RailRoute::for('payout_phone')->rail, RailRoute::for('payout_phone')->audience, RailRoute::for('payout_phone')->approved_by]);

        // Only the test list gets it while the audience is "named"
        config(['rails.collect_only_for' => ['jane@example.test']]);
        $rails = app(\App\Integrations\Rails::class);
        $this->assertSame('cloud9', $rails->paying(User::factory()->create(['email' => 'jane@example.test'])));
        // Everyone else: Cloud9 is the default once connected (the paybill only takes over when Cloud9 refuses)
        $this->assertSame(['cloud9', 'cloud9'], [$rails->paying(User::factory()->create()), $rails->collecting(User::factory()->create())]);
        config(['rails.prefer_cloud9' => false]);
        $this->assertSame('simulator', $rails->paying(User::factory()->create()));
        config(['rails.prefer_cloud9' => true]);

        // Cloud9 can't be chosen before it is connected
        Integration::where('provider', 'cloud9')->delete();
        $this->actingAs($maker)->post('/admin/rails/changes', ['movement' => 'collect', 'rail' => 'cloud9', 'audience' => 'named', 'reason' => 'x'])->assertSessionHasErrors('rail');

        $this->actingAs($maker)->get('/admin/rails/activity')->assertOk()->assertSee('Rail activity');
    }

    public function test_sandbox_checks_run_against_cloud9_only_in_the_sandbox(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create(['phone' => '+254712345678']);
        $admin->assignRole('super_admin');
        Http::fake([self::BASE.'wallets/' => Http::response(['results' => [['wallet_id' => '7VXW9MJD', 'wallet_type' => 'MAIN', 'currency' => 'KES', 'available_balance' => '25000.00',
            'mpesa_paybill' => ['paybill_number' => '123456', 'account' => 482915]]]])]);
        $this->actingAs($admin)->post('/admin/rails/test', ['check' => 'wallets'])->assertSessionHas('cloud9_test', fn ($t) => $t['ok'] && str_contains($t['summary'], '7VXW9MJD MAIN KES 25000.00'));

        Integration::where('provider', 'cloud9')->first()->update(['credentials' => ['environment' => 'live', 'api_key' => 'tokenLivexyz']]);
        $this->actingAs($admin)->post('/admin/rails/test', ['check' => 'payout'])->assertSessionHasErrors('check');
    }

    public function test_money_in_cloud9_refuses_goes_to_sharets_own_mpesa_paybill_by_default(): void
    {
        $this->assertSame('daraja', config('rails.collect_fallback'));   // the paybill is Cloud9's backup by default
        $this->route('collect', 'cloud9');   // no fallback set on Payment rails
        Integration::create(['company_id' => null, 'provider' => 'mpesa_sandbox', 'enabled' => true, 'credentials' => [
            'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'shortcode' => '174379', 'passkey' => 'pk']]);
        Http::fake([
            self::BASE.'payin/deposits/init/' => Http::response(['error' => 'Deposits are paused.'], 400),
            'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 't', 'expires_in' => 3599]),
            'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_CO_1']),
        ]);
        $order = $this->orders->confirm($this->orders->topUp($this->person(), '100'));
        $req = RailRequest::find($order->collect_request_id);
        $this->assertSame(['daraja', 'cloud9', 'pending', 'ws_CO_1'], [$req->rail, $req->meta['fell_back_from'], $req->status, $req->provider_reference]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'stkpush') && $r['PhoneNumber'] === '254712345678');

        // Switched off: no default, Cloud9's refusal stands
        config(['rails.collect_fallback' => null]);
        $second = $this->orders->confirm($this->orders->topUp($this->person('0712345679'), '100'));
        $this->assertSame(['cloud9', 'failed'], [RailRequest::find($second->collect_request_id)->rail, $second->status]);
    }
}
