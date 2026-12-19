<?php

namespace Tests\Feature\Fx;

use App\Fx\Rates;
use App\Models\Integration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Cloud9 as the FX source (19 Dec): its price + KES 1.30 buying a dollar, − KES 2.00 selling; CBK no longer needed. */
class Cloud9FxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['fx.base' => 'cloud9']);
        Integration::create(['company_id' => null, 'provider' => 'cloud9', 'enabled' => true, 'credentials' => ['environment' => 'sandbox', 'api_key' => 'tokenTestabc']]);
        Http::fake([
            '*/fx/rates/?from=KES&to=USD' => Http::response(['from' => 'KES', 'to' => 'USD', 'rate' => '0.00746268']),   // KES 134.00 buys USD 1
            '*/fx/rates/?from=USD&to=KES' => Http::response(['from' => 'USD', 'to' => 'KES', 'rate' => '127.00000000']),  // USD 1 sells for KES 127.00
            'www.centralbank.go.ke/*' => Http::response('', 307),   // CBK blocks bots
        ]);
    }

    public function test_customers_get_cloud9s_price_with_sharets_fixed_shillings_and_no_cbk_rate_is_needed(): void
    {
        $r = app(Rates::class);
        $this->assertSame('135.3001', $r->kesPer('USD', 'buy'));    // 134.0001 + 1.30
        $this->assertSame('125.0000', $r->kesPer('USD', 'sell'));   // 127.00 − 2.00
        $q = $r->quote('KES', 'USD', 1_353_00);   // KES 1,353 → about USD 10
        $this->assertSame('USD', $q['to'] ?? 'USD');
        $this->assertNotEmpty($q);
    }

    public function test_when_cbk_blocks_the_daily_job_records_cloud9s_mid_rate(): void
    {
        $this->artisan('fx:cbk')->expectsOutputToContain("recorded Cloud9's mid-rate")->assertSuccessful();
        $row = DB::table('fx_rates')->where('pair', 'KES/USD')->latest('id')->first();
        $this->assertSame('cloud9', $row->source);
        $this->assertSame('130.50', number_format(1 / (float) $row->rate, 2));   // middle of 134.00 and 127.00
        $this->artisan('fx:cbk')->assertSuccessful();   // again the same day: nothing new
        $this->assertSame(1, DB::table('fx_rates')->where('pair', 'KES/USD')->count());
    }
}
