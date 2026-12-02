<?php

namespace Tests\Feature\Rails;

use App\Models\Integration;
use App\Ramp\RailMargins;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Sharet's rate is the standard: a rail that costs more is flagged to negotiate with, never passed on. */
class RailMarginsTest extends TestCase
{
    use RefreshDatabase;

    public function test_cloud9s_dollar_rate_above_sharets_is_flagged_and_sharets_price_stays(): void
    {
        Integration::create(['company_id' => null, 'provider' => 'cloud9', 'enabled' => true, 'credentials' => ['environment' => 'sandbox', 'api_key' => 'tokenTestabc']]);
        app(\App\Fx\Rates::class)->record('KES/USD', bcdiv('1', '130.11', 8), null, null, true, 'CBK mean USD 1 = KES 130.11', 'cbk');
        Http::fake([
            '*fx/rates/?from=KES&to=USD' => Http::response(['rate' => '0.00757575']),   // KES 132.00 per USD
            '*fx/rates/?from=USD&to=KES' => Http::response(['rate' => '127.00']),
        ]);

        $r = RailMargins::check();
        $usd = $r['fx'][0];
        $this->assertSame('131.4100', $usd['sharet_buy']);            // Sharet's own price: CBK + KES 1.30, unchanged
        $this->assertSame('127.1100', $usd['sharet_sell']);           // CBK − KES 3.00
        $this->assertSame('-0.5901', $usd['margin_buy']);             // Cloud9 charges more than Sharet does
        $this->assertTrue(str_contains($r['flags'][0], "Cloud9's USD rate costs Sharet KES 0.5901 per USD more") && str_contains($r['flags'][0], 'Talk to Cloud9'));
        $this->assertSame('-0.1100', $usd['margin_sell']);
        $this->assertCount(2, $r['flags']);

        // Customers still get Sharet's rate, not Cloud9's
        $this->assertSame('131.41', app(\App\Fx\Rates::class)->kesPer('USD', 'buy', null, 2));
    }
}
