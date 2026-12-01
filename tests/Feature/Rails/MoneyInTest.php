<?php

namespace Tests\Feature\Rails;

use App\Integrations\Daraja\DarajaRail;
use App\Ledger\Invariants;
use App\Ledger\Ledger;
use App\Models\Integration;
use App\Models\RailOutsideMove;
use App\Models\RampOrder;
use App\Models\System;
use App\Models\UnmatchedDeposit;
use App\Models\User;
use App\Ramp\RampOrders;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Every shilling paid to Sharet's paybill or Cloud9 wallet is registered with who paid it, and only placed money is spendable. */
class MoneyInTest extends TestCase
{
    use RefreshDatabase;

    private const C9 = 'https://sandbox-wallets.cloud9.money/api/v1/';

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'rails.collect_only_for' => [], 'aml.enabled' => false]);
        $this->seed([LedgerAccountSeeder::class]);
        $this->ledger = app(Ledger::class);
        Http::preventStrayRequests();   // nothing here may reach a real Cloud9 or Safaricom
        Integration::create(['company_id' => null, 'provider' => 'mpesa_sandbox', 'enabled' => true, 'credentials' => [
            'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'shortcode' => '600999', 'passkey' => 'pk']]);
        Integration::create(['company_id' => null, 'provider' => 'cloud9', 'enabled' => true, 'credentials' => [
            'environment' => 'sandbox', 'api_key' => 'tokenTestabc', 'payin_secret' => 'in-secret', 'payout_secret' => 'out-secret', 'wallet_id' => '9P45PP4B']]);
    }

    private function c2b(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/rails/daraja/c2b/'.DarajaRail::callbackToken().'/confirmation', $over + [
            'TransactionType' => 'Pay Bill', 'TransID' => 'TLK7AB12CD', 'TransAmount' => '1000.00', 'BusinessShortCode' => '600999',
            'BillRefNumber' => '0712345678', 'MSISDN' => '2547 ***** 678', 'FirstName' => 'JANE', 'LastName' => 'WANJIRU']);
    }

    private function switchC2b(bool $on): void
    {
        $s = System::settings();
        $s->forceFill(['settings' => array_replace_recursive($s->settings ?? [], ['rails' => ['c2b' => $on]])])->save();
    }

    private function staff(): User
    {
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        return $admin;
    }

    public function test_c2b_while_paused_registers_every_payment_and_credits_nobody_until_staff_place_it(): void
    {
        $jane = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $this->postJson('/rails/daraja/c2b/wrong/confirmation', [])->assertNotFound();

        $this->c2b()->assertOk()->assertJson(['ResultCode' => 0]);
        $this->c2b()->assertOk();   // Safaricom resends: registered once

        $d = UnmatchedDeposit::sole();
        $this->assertSame(['daraja', 'c2b:TLK7AB12CD', 'TLK7AB12CD', 100_000, 'open'], [$d->rail, $d->provider_reference, $d->receipt, $d->amount, $d->status]);
        $this->assertStringContainsString('JANE WANJIRU', $d->payer);
        $this->assertSame(0, app(RampOrders::class)->walletBalance($jane));            // nothing credited
        $this->assertSame([100_000, 100_000], [$this->ledger->account('1110')->fresh()->natural(), $this->ledger->account('2900')->fresh()->natural()]);

        // Staff place it with a reason: into Jane's wallet, shown in her activity
        $this->staff();
        $this->get('/admin/rails')->assertOk()->assertSee('Money in waiting to be placed')->assertSee('Paused');
        $this->post("/admin/rails/money-in/{$d->id}/place", ['as' => 'customer', 'customer' => '0712345678', 'reason' => 'short'])->assertSessionHasErrors('reason');
        $this->post("/admin/rails/money-in/{$d->id}/place", ['as' => 'customer', 'customer' => '0799999999', 'reason' => 'Jane called with the M-PESA message'])->assertSessionHasErrors('customer');
        $this->post("/admin/rails/money-in/{$d->id}/place", ['as' => 'customer', 'customer' => '0712345678', 'reason' => 'Jane called with the M-PESA message'])->assertSessionHasNoErrors();
        $this->assertSame(100_000, app(RampOrders::class)->walletBalance($jane));
        $this->assertSame(0, $this->ledger->account('2900')->fresh()->natural());
        $this->assertSame(['placed', 'customer', $jane->id], [$d->fresh()->status, $d->fresh()->placed_as, $d->fresh()->placed_user_id]);
        $this->assertSame('paid', RampOrder::where('user_id', $jane->id)->sole()->status);
        $this->post("/admin/rails/money-in/{$d->id}/place", ['as' => 'owner', 'reason' => 'a second time should fail'])->assertSessionHasErrors('as');
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()));
    }

    public function test_c2b_switched_on_credits_the_wallet_its_account_number_names_and_queues_the_rest(): void
    {
        $jane = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $this->switchC2b(true);

        $this->c2b()->assertOk();
        $this->c2b()->assertOk();   // resent: once
        $o = RampOrder::where('user_id', $jane->id)->sole();
        $this->assertSame(['paid', 'daraja'], [$o->status, $o->rail]);
        $this->assertGreaterThan(0, app(RampOrders::class)->walletBalance($jane));
        $this->assertSame('TLK7AB12CD', $o->reference());   // the customer sees the M-PESA receipt, never an internal id

        $this->c2b(['TransID' => 'TLK7AB99ZZ', 'BillRefNumber' => 'INVOICE 7']);
        $this->assertSame('Account number "INVOICE 7" names no Sharet account', UnmatchedDeposit::sole()->why_unmatched);
    }

    public function test_money_from_sharets_own_paybill_into_cloud9_is_registered_as_a_move_between_rails_never_in_the_ledger(): void
    {
        $deposit = ['id' => 'DPX9', 'status' => 'SUCCESS', 'provider' => 'MPESA-C2B', 'amount' => '5000.00', 'net_amount' => '4985.00', 'charge' => '15.00',
            'phone_number' => '600999', 'narration' => 'SHARET ENTERPRISES 600999', 'provider_reference' => 'TLM1QQ2W3E', 'reference' => 'SHARET'];
        Http::fake([self::C9.'payin/deposits/DPX9/' => Http::response($deposit)]);
        $this->postJson('/rails/cloud9/callback', ['event_type' => 'PAYIN'] + $deposit, ['X-Cloud9-Callback-Secret' => 'in-secret'])->assertOk();
        $this->postJson('/rails/cloud9/callback', ['event_type' => 'PAYIN'] + $deposit, ['X-Cloud9-Callback-Secret' => 'in-secret'])->assertOk();

        $d = UnmatchedDeposit::sole();
        $this->assertSame(['cloud9', 498_500, 'rail_move'], [$d->rail, $d->amount, $d->suggested]);
        $this->assertSame(498_500, $this->ledger->account('1160')->fresh()->natural());

        $admin = $this->staff();
        $this->post("/admin/rails/money-in/{$d->id}/place", ['as' => 'rail_move', 'reason' => 'Paybill topping up the Cloud9 float'])->assertSessionHasNoErrors();
        // Out of the ledger again; logged "outside Sharet"; Cloud9's float counts it
        $this->assertSame([0, 0], [$this->ledger->account('1160')->fresh()->natural(), $this->ledger->account('2900')->fresh()->natural()]);
        $m = RailOutsideMove::sole();
        $this->assertSame(['1120', '1160', 498_500, 'outside_sharet', $admin->id], [$m->from_account, $m->to_account, $m->amount, $m->flag, $m->recorded_by]);
        $this->assertSame(498_500, \App\Integrations\RailFloat::booked('1160'));
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()));
    }

    public function test_the_c2b_urls_are_registered_with_safaricom_only_once_switched_on(): void
    {
        Http::fake([
            'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 't', 'expires_in' => 3599]),
            'sandbox.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response(['ResponseCode' => '0', 'ResponseDescription' => 'Success']),
        ]);
        $this->artisan('mpesa:c2b-register')->assertFailed();
        Http::assertNothingSent();
        $this->switchC2b(true);
        $this->artisan('mpesa:c2b-register')->assertSuccessful();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'registerurl') && $r['ShortCode'] === '600999' && $r['ResponseType'] === 'Completed'
            && str_contains($r['ConfirmationURL'], '/rails/daraja/c2b/'.DarajaRail::callbackToken().'/confirmation'));
    }
}
