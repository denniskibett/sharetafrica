<?php

namespace Tests\Feature\Rails;

use App\Ledger\Invariants;
use App\Models\User;
use App\Ramp\Pricing;
use App\Ramp\RampOrders;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Personal card top-ups land in full; card money pays Sharet's 0.5% when it leaves (19 Dec). */
class CardExitFeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LedgerAccountSeeder::class);
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'rails.collect_only_for' => []]);
    }

    private function wallet(int $shillings, int $cardShillings, bool $business = false, string $phone = '0712345678'): User
    {
        $u = User::factory()->create(['phone' => $phone, 'name' => 'Jane Wanjiru']);
        $u->forceFill(['kyc_level' => 'standard', 'is_business_wallet' => $business])->save();
        $orders = app(RampOrders::class);
        $o = $orders->confirm($orders->topUp($u, (string) $shillings));
        while (! $o->final()) {
            $o = $orders->refresh($o);
        }
        $u->forceFill(['card_funded' => $cardShillings * 100])->save();   // as if that much came in by card

        return $u->fresh();
    }

    private function pay(User $u, string $amount)
    {
        $orders = app(RampOrders::class);

        return $orders->quote($u->fresh(), 'phone', ['phone' => '0722000123'], $amount, null, 'wallet');
    }

    public function test_card_money_pays_half_a_percent_only_on_the_part_that_leaves_and_is_spent_last(): void
    {
        $u = $this->wallet(3000, 2000);   // 1,000 from M-PESA, 2,000 from card
        $orders = app(RampOrders::class);

        $this->assertSame(0, $orders->cardPart($u, 50000));          // 500: covered by the M-PESA money
        $this->assertSame(150000, $orders->cardPart($u, 250000));    // 2,500: 1,000 M-PESA + 1,500 card

        $o = $this->pay($u, '2500');
        $plain = Pricing::quote(250000, null, $u);
        $this->assertSame($plain['fee'] + 750, $o->fee);              // + 0.5% of 1,500.00 = 7.50
        $this->assertSame(150000, $o->destination['card_part']);

        $o = $orders->confirm($o);
        while (! $o->final()) {
            $o = $orders->refresh($o);
        }
        $this->assertSame('paid', $o->status);
        // 2,000 card - 1,500 sent = 500, but the fees came out of the wallet too: what's left (444.00) is all card money
        $this->assertSame($orders->walletBalance($u->fresh()), $u->fresh()->card_funded);
        $this->assertLessThan(50000, $u->fresh()->card_funded);
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()));
    }

    public function test_money_that_never_came_by_card_and_businesses_pay_nothing_extra(): void
    {
        $u = $this->wallet(3000, 0);
        $this->assertSame(Pricing::quote(100000, null, $u)['fee'], $this->pay($u, '1000')->fee);

        $biz = $this->wallet(3000, 2000, true, '0712345679');   // businesses pay at top-up instead
        $this->assertSame(0, app(RampOrders::class)->cardPart($biz, 250000));
    }
}
