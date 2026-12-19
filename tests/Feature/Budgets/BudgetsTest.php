<?php

namespace Tests\Feature\Budgets;

use App\Budgets\Budgets;
use App\Budgets\Savings;
use App\Ledger\Invariants;
use App\Models\Budget;
use App\Models\Integration;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Support\Payees;
use App\Support\TransactionPin;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** v2.32: budgets never block; the Savings pot is real, ring-fenced ledger money. */
class BudgetsTest extends TestCase
{
    use RefreshDatabase;

    private RampOrders $orders;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'rails.collect_only_for' => []]);
        $this->seed(LedgerAccountSeeder::class);
        $this->orders = app(RampOrders::class);
        Http::fake(['kenyasms.com/*' => Http::response(['success' => true, 'data' => ['message_id' => 'm1', 'status' => 'queued']], 201)]);
        Integration::create(['provider' => 'kenyasms', 'enabled' => true, 'credentials' => ['api_url' => 'https://kenyasms.com/api/v1', 'api_key' => 'ks_live_x', 'sender_id' => 'SHARET']]);
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00', 'Africa/Nairobi')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(): User
    {
        $u = User::factory()->create(['phone' => '0712345678', 'name' => 'Grace Wanjiru']);
        $u->forceFill(['kyc_level' => 'standard'])->save();
        TransactionPin::set($u, '4826');

        return $u->fresh();
    }

    private function settle(\App\Models\RampOrder $o): \App\Models\RampOrder
    {
        while (! $o->final()) {
            $o = $this->orders->refresh($o);
        }

        return $o;
    }

    private function fund(User $u, string $amount): void
    {
        $this->settle($this->orders->confirm($this->orders->topUp($u, $amount)));
    }

    private function pay(User $u, string $amount, ?string $tag = null, ?string $category = null, string $phone = '0722000123'): \App\Models\RampOrder
    {
        return $this->settle($this->orders->confirm($this->orders->quote($u->fresh(), 'phone', ['phone' => $phone], $amount, null, 'wallet', null, $tag, $category)));
    }

    private function books(): void
    {
        $r = app(Invariants::class)->run();
        $this->assertTrue(Invariants::passed($r), json_encode($r, JSON_PRETTY_PRINT));
    }

    private function sms(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => str_contains($r->url(), '/sms/send'))->map(fn ($r) => $r['message'])->values()->all();
    }

    private function budget(array $overview, string $kind): array
    {
        return collect($overview['budgets'])->firstWhere('kind', $kind);
    }

    public function test_defaults_are_suggested_the_first_time_budgets_are_opened(): void
    {
        $u = $this->person();
        $o = Budgets::overview($u);
        $this->assertSame(['fun', 'monthly', 'business', 'savings'], array_column($o['budgets'], 'kind'));
        $this->assertSame(4, Budget::where('user_id', $u->id)->count());
        Budgets::overview($u);
        $this->assertSame(4, Budget::where('user_id', $u->id)->count());   // seeded once
    }

    public function test_payments_count_by_tag_and_category_and_never_block(): void
    {
        $u = $this->person();
        $this->fund($u, '60000');
        Budgets::overview($u);
        Budgets::update($u, 'fun', ['amount' => '1000']);
        Budgets::update($u, 'monthly', ['amount' => '2000']);
        Budgets::update($u, 'business', ['amount' => '1000']);

        $this->pay($u, '300', 'personal', 'Food');          // Monthly + Fun
        $this->pay($u, '500', 'personal', 'Rent');          // Monthly only (not a fun category)
        $this->pay($u, '900', 'business', 'Stock');         // Business only
        $o = Budgets::overview($u);
        $this->assertSame('300.00', $this->budget($o, 'fun')['spent']);
        $this->assertSame('800.00', $this->budget($o, 'monthly')['spent']);
        $this->assertSame('900.00', $this->budget($o, 'business')['spent']);
        $this->assertSame('amber', $this->budget($o, 'business')['state']);   // 90%
        $this->assertSame('ok', $this->budget($o, 'fun')['state']);

        // over the limit: the payment still goes through, the card turns red
        $paid = $this->pay($u, '400', 'business', 'Stock');
        $this->assertSame('paid', $paid->status);
        $o = Budgets::overview($u);
        $this->assertSame('red', $this->budget($o, 'business')['state']);
        $this->assertSame('300.00', $this->budget($o, 'business')['over_by']);
        $this->assertSame(130, $this->budget($o, 'business')['percent']);
    }

    public function test_alerts_go_out_once_at_80_and_once_at_100(): void
    {
        $u = $this->person();
        $this->fund($u, '60000');
        Budgets::overview($u);
        Budgets::update($u, 'fun', ['amount' => '1000']);

        $this->pay($u, '700', 'personal', 'Food');
        $this->assertSame(0, collect($this->sms())->filter(fn ($m) => str_contains($m, 'Fun budget'))->count());
        $this->pay($u, '150', 'personal', 'Food');   // 85%
        $this->pay($u, '20', 'personal', 'Food');    // still under 100: no second 80% message
        $this->assertSame(1, collect($this->sms())->filter(fn ($m) => str_contains($m, '80% of your Fun budget'))->count());
        $this->pay($u, '200', 'personal', 'Food');   // over
        $this->pay($u, '100', 'personal', 'Food');   // more over: nothing more
        $msgs = collect($this->sms())->filter(fn ($m) => str_contains($m, 'Fun budget'));
        $this->assertSame(2, $msgs->count());
        $this->assertTrue($msgs->contains(fn ($m) => str_contains($m, 'used all of your Fun budget')));
    }

    public function test_the_savings_pot_is_ring_fenced_ledger_money_payments_cannot_spend(): void
    {
        $u = $this->person();
        $this->fund($u, '1000');

        $m = Savings::add($u, 60000, 'k1');
        $this->assertSame('in', $m->direction);
        $this->assertSame(60000, Savings::balance($u));
        $this->assertSame(40000, $this->orders->walletBalance($u));   // the balance excludes the pot
        $this->assertSame(1, \App\Models\LedgerJournal::where('type', 'savings_in')->count());
        $this->assertSame('2120', $this->accountCode(Savings::account($u)));
        Savings::add($u, 60000, 'k1');   // the same key again posts nothing
        $this->assertSame(60000, Savings::balance($u));
        $this->books();

        // a payment bigger than the wallet fails even though wallet + pot would cover it
        try {
            $this->pay($u, '600');
            $this->fail('A payment must not reach the savings pot.');
        } catch (ValidationException) {
        }
        $this->assertSame(60000, Savings::balance($u));
        // and a transfer cannot either
        $other = User::factory()->create(['phone' => '0733111222', 'name' => 'Other Person']);
        $this->expectException(ValidationException::class);
        try {
            $this->orders->transfer($u, \App\Support\Handle::for($other), '600');
        } finally {
            $this->books();
        }
    }

    public function test_withdraw_returns_money_free_and_cannot_overdraw_and_safeguarding_holds(): void
    {
        $u = $this->person();
        $this->fund($u, '1000');
        Savings::add($u, 50000, 'a');
        Savings::withdraw($u, 20000, 'w1');
        $this->assertSame(30000, Savings::balance($u));
        $this->assertSame(70000, $this->orders->walletBalance($u));
        $this->assertSame(0, \App\Models\RampOrder::where('destination_type', 'savings')->count());   // no rail, no order, no fee
        $this->books();
        try {
            Savings::withdraw($u, 40000, 'w2');
            $this->fail('Cannot withdraw more than the pot holds.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
        try {
            Savings::add($u, 100000, 'too-much');
            $this->fail('Cannot add more than the wallet holds.');
        } catch (ValidationException) {
        }
        // the pot counts as money owed to the customer in the safeguarding check
        $check = collect(app(Invariants::class)->run())->firstWhere('check', 'Safeguarded money covers what customers are owed');
        $this->assertSame('ok', $check['status']);
        $this->assertContains('2120', config('ledger.customer_liabilities'));
        $this->artisan('ledger:check')->assertSuccessful();
    }

    public function test_round_ups_save_the_change_to_the_next_ten_and_are_off_by_default(): void
    {
        $u = $this->person();
        $this->fund($u, '1000');
        $this->pay($u, '53');
        $this->assertSame(0, Savings::balance($u));   // default off
        Budgets::update($u, 'savings', ['round_ups' => true]);
        $o = $this->pay($u, '53');
        $this->assertSame(700, Savings::balance($u));   // 53 -> 60
        $this->assertSame(1, \App\Models\SavingsMove::where('source', 'roundup')->where('order_id', $o->id)->count());
        $this->pay($u, '60', null, null, '0722000999');   // already a multiple of 10: no change
        $this->assertSame(700, Savings::balance($u));
        $this->books();
    }

    public function test_streak_and_month_end_recap(): void
    {
        $u = $this->person();
        $this->fund($u, '20000');
        Budgets::overview($u);
        Budgets::update($u, 'savings', ['amount' => '1000']);
        // November and October on target, December not yet
        foreach (['2026-10-15', '2026-11-15'] as $d) {
            Carbon::setTestNow(Carbon::parse("$d 12:00", 'Africa/Nairobi')->utc());
            Savings::add($u, 100000, "m$d");
        }
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00', 'Africa/Nairobi')->utc());
        $this->assertSame(2, Savings::streak($u));
        Savings::add($u, 100000, 'dec');
        $this->assertSame(3, Savings::streak($u));

        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00', 'Africa/Nairobi')->utc());
        $this->pay($u, '300', 'personal', 'Food');
        $this->pay($u, '700', 'personal', 'Rent');
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00', 'Africa/Nairobi')->utc());
        $this->pay($u, '400', 'personal', 'Rent');
        $r = Budgets::recap($u, Carbon::parse('2026-11-15', 'Africa/Nairobi'));
        $this->assertSame('1,000.00', $r['spent']);
        $this->assertSame(2, $r['payments']);
        $this->assertSame('Rent', $r['top_categories'][0]['category']);
        $this->assertSame('1,000.00', $r['saved']);
        $this->assertGreaterThanOrEqual(1, $r["budgets_on_track"]);
        $dec = Budgets::recap($u, Carbon::parse('2026-12-10', 'Africa/Nairobi'));
        $this->assertSame('400.00', $dec['spent']);
    }

    public function test_savings_reminders_once_a_day_never_in_quiet_hours_and_stop_when_the_target_is_met(): void
    {
        $u = $this->person();
        $this->fund($u, '20000');
        Budgets::overview($u);
        Budgets::update($u, 'savings', ['amount' => '1500', 'rhythm' => 'weekly']);

        Carbon::setTestNow(Carbon::parse('2026-12-10 22:30', 'Africa/Nairobi')->utc());
        $this->assertSame(0, Savings::remindAll());   // quiet hours
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Africa/Nairobi')->utc());
        $this->assertSame(1, Savings::remindAll());
        $this->assertSame(0, Savings::remindAll());   // not twice in a day
        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00', 'Africa/Nairobi')->utc());
        $this->assertSame(0, Savings::remindAll());   // weekly
        Carbon::setTestNow(Carbon::parse('2026-12-17 09:00', 'Africa/Nairobi')->utc());
        Savings::add($u, 150000, 'target');           // target met this month
        $this->assertSame(0, Savings::remindAll());
        $this->assertSame(1, collect($this->sms())->filter(fn ($m) => str_contains($m, 'top up your Savings'))->count());

        Budgets::update($u, 'savings', ['rhythm' => 'off']);
        Carbon::setTestNow(Carbon::parse('2027-01-20 09:00', 'Africa/Nairobi')->utc());
        $this->assertSame(0, Savings::remindAll());
    }

    private function accountCode(\App\Models\LedgerAccount $a): string
    {
        return $a->code;
    }
}
