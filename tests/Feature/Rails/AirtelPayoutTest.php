<?php

namespace Tests\Feature\Rails;

use App\Integrations\Cloud9\Cloud9Rail;
use App\Models\Integration;
use App\Models\User;
use App\Ramp\Destination;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AirtelPayoutTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://sandbox-wallets.cloud9.money/api/v1/';

    public function test_kenyan_numbers_are_told_apart_by_network(): void
    {
        foreach (['0733123456', '0752123456', '0762123456', '0788123456', '0100123456', '0102123456', '+254 785 123 456'] as $n) {
            $this->assertSame('airtel', Destination::network($n), $n);
        }
        foreach (['0712345678', '0722000000', '0110123456', '0757123456', '0768123456', '0799123456', '0740123456'] as $n) {
            $this->assertSame('safaricom', Destination::network($n), $n);
        }
        $this->assertSame('telkom', Destination::network('0772123456'));
        $this->assertSame('equitel', Destination::network('0763123456'));
        $this->assertNull(Destination::network('0612345678'));
        $this->assertSame('AIRTEL-B2C', Cloud9Rail::phoneProvider('254733123456'));
        $this->assertSame('MPESA-B2C', Cloud9Rail::phoneProvider('254712345678'));
    }

    public function test_a_payout_to_an_airtel_number_goes_to_airtel_money_and_mpesa_numbers_stay_on_mpesa(): void
    {
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'rails.collect_only_for' => []]);
        $this->seed([LedgerAccountSeeder::class]);
        Integration::create(['company_id' => null, 'provider' => 'cloud9', 'enabled' => true, 'credentials' => [
            'environment' => 'sandbox', 'api_key' => 'tokenTestabc', 'payin_secret' => 'in', 'payout_secret' => 'out', 'wallet_id' => '9P45PP4B',
        ]]);
        $u = User::factory()->create(['phone' => '0712345678', 'name' => 'Jane Wanjiru']);
        $u->forceFill(['kyc_level' => 'basic'])->save();
        $orders = app(\App\Ramp\RampOrders::class);
        config(['rails.prefer_cloud9' => false]);
        $orders->refresh($orders->confirm($orders->topUp($u, '3000')));
        config(['rails.prefer_cloud9' => true]);
        Http::fake([
            self::BASE.'wallets/' => Http::response(['results' => [['wallet_id' => '9P45PP4B', 'currency' => 'KES', 'wallet_type' => 'MAIN', 'current_balance' => '5000.00', 'available_balance' => '5000.00']]]),
            self::BASE.'payout/payouts/quote/*' => Http::response(['charge' => '0.00', 'taxes' => '0.00']),
            self::BASE.'payout/payouts/init/' => Http::sequence()->push(['id' => 'AIR1', 'status' => 'PENDING'])->push(['id' => 'MP1', 'status' => 'PENDING']),
        ]);

        $this->assertSame('paying', $orders->confirm($orders->quote($u->fresh(), 'phone', ['phone' => '0733 123 456'], '300', null, 'wallet'))->status);
        $this->assertSame('paying', $orders->confirm($orders->quote($u->fresh(), 'phone', ['phone' => '0722000000'], '200', null, 'wallet'))->status);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'payout/payouts/init/') && $r['provider'] === 'AIRTEL-B2C' && $r['account'] === '254733123456');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'payout/payouts/init/') && $r['provider'] === 'MPESA-B2C' && $r['account'] === '254722000000');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'payout/payouts/quote/') && str_contains($r->url(), 'provider=AIRTEL-B2C'));
        $this->assertSame('Airtel Money', Cloud9Rail::network('AIRTEL-B2C'));
        $this->artisan('ledger:check')->assertSuccessful();
    }
}
