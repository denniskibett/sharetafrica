<?php

namespace Tests\Feature\Schedules;

use App\Models\Integration;
use App\Models\Payee;
use App\Models\RampOrder;
use App\Models\ScheduledPayment;
use App\Models\ScheduledPaymentRun;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Schedules\Runner;
use App\Schedules\Schedules;
use App\Support\Payees;
use App\Support\TransactionPin;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** v2.32: scheduled payments: dates, auto-pay once, short balance, remind-me, frozen, notices. */
class SchedulesTest extends TestCase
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
        $this->at('2026-12-22 08:30');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A Nairobi wall-clock time. */
    private function at(string $nairobi): void
    {
        Carbon::setTestNow(Carbon::parse($nairobi, 'Africa/Nairobi')->utc());
    }

    private function person(): User
    {
        $u = User::factory()->create(['phone' => '0712345678', 'name' => 'Grace Wanjiru', 'email' => 'grace@example.test']);
        $u->forceFill(['kyc_level' => 'basic'])->save();
        TransactionPin::set($u, '4826');

        return $u->fresh();
    }

    private function fund(User $u, string $amount): void
    {
        $o = $this->orders->confirm($this->orders->topUp($u, $amount));
        while (! $o->final()) {
            $o = $this->orders->refresh($o);
        }
    }

    private function payee(User $u, string $phone = '0722910044', string $name = 'Landlord', string $category = 'Rent'): Payee
    {
        return Payees::save($u, ['type' => 'phone', 'destination' => ['phone' => $phone], 'name' => $name, 'category' => $category]);
    }

    private function make(User $u, Payee $p, array $over = []): ScheduledPayment
    {
        return Schedules::create($u, $over + ['payee_id' => $p->id, 'amount' => '500', 'frequency' => 'monthly_day', 'start_date' => '2026-12-22', 'mode' => 'auto_pay', 'pin' => '4826']);
    }

    private function sms(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => str_contains($r->url(), '/sms/send'))->map(fn ($r) => $r['message'])->values()->all();
    }

    public function test_dates_day_31_last_day_weekly_every_n_weeks_and_end_rules(): void
    {
        $u = $this->person();
        $p = $this->payee($u);
        $dates = fn (ScheduledPayment $s, int $n) => collect(range(0, $n - 1))->map(fn ($i) => Schedules::occurrence($s, $i)->toDateString())->all();

        $this->at('2026-01-05 09:00');
        $m31 = $this->make($u, $p, ['start_date' => '2026-01-31', 'day' => 31]);
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31'], $dates($m31, 5));   // day 31 = last day of a shorter month
        $last = $this->make($u, $p, ['frequency' => 'last_day_of_month', 'start_date' => '2026-02-10']);
        $this->assertSame(['2026-02-28', '2026-03-31', '2026-04-30'], $dates($last, 3));
        $weekly = $this->make($u, $p, ['frequency' => 'weekly', 'start_date' => '2026-01-07']);
        $this->assertSame(['2026-01-07', '2026-01-14'], $dates($weekly, 2));
        $every = $this->make($u, $p, ['frequency' => 'every_n_weeks', 'interval' => 3, 'start_date' => '2026-01-07']);
        $this->assertSame(['2026-01-07', '2026-01-28', '2026-02-18'], $dates($every, 3));
        // the first payment of a monthly "day 1" starting on the 15th is the 1st of next month
        $this->assertSame('2026-02-01', Schedules::dateOnOrAfter($this->make($u, $p, ['start_date' => '2026-01-15', 'day' => 1]), Carbon::parse('2026-01-15', 'Africa/Nairobi'))->toDateString());
        // next_run_at is 08:00 Nairobi on the date, in UTC
        $this->assertSame('2026-01-07 05:00:00', $weekly->fresh()->next_run_at->toDateTimeString());

        $once = $this->make($u, $p, ['frequency' => 'once', 'start_date' => '2026-01-09']);
        $this->assertNull(Schedules::dateOnOrAfter($once, Carbon::parse('2026-01-10', 'Africa/Nairobi')));
        $after = $this->make($u, $p, ['frequency' => 'weekly', 'start_date' => '2026-01-07', 'end_mode' => 'after_n', 'end_after' => 2]);
        $this->assertNotNull($after->next_run_at);
        $this->expectException(ValidationException::class);   // auto-pay needs the PIN once
        Schedules::create($u, ['payee_id' => $p->id, 'amount' => '500', 'frequency' => 'once', 'start_date' => '2026-01-09', 'mode' => 'auto_pay', 'pin' => '9999']);
    }

    public function test_the_pin_is_checked_once_and_never_stored_and_remind_me_needs_none(): void
    {
        $u = $this->person();
        $p = $this->payee($u);
        $s = $this->make($u, $p);
        $this->assertNotNull($s->pin_approved_at);
        $this->assertStringNotContainsString('4826', json_encode($s->fresh()->toArray()));
        $r = $this->make($u, $p, ['mode' => 'remind_me', 'pin' => null]);
        $this->assertNull($r->pin_approved_at);
    }

    public function test_auto_pay_pays_once_even_when_the_job_runs_twice(): void
    {
        $u = $this->person();
        $this->fund($u, '5000');
        $s = $this->make($u, $this->payee($u));

        Runner::tick();
        Runner::tick();
        $this->at('2026-12-22 08:45');
        Runner::tick();

        $orders = RampOrder::where('user_id', $u->id)->where('destination_type', 'phone')->get();
        $this->assertCount(1, $orders);
        $this->assertSame('paid', $orders[0]->status);
        $this->assertSame('personal', $orders[0]->tag);
        $this->assertSame('Rent', $orders[0]->category);
        $this->assertSame(1, ScheduledPaymentRun::count());
        $this->assertSame('paid', ScheduledPaymentRun::first()->status);
        $this->assertSame('2027-01-22', Schedules::nextDate($s->fresh())->toDateString());   // moved on to next month
        // the unique key itself refuses a second row for a date
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        ScheduledPaymentRun::create(['scheduled_payment_id' => $s->id, 'run_date' => '2026-12-22', 'status' => 'pending']);
    }

    public function test_a_short_balance_pays_nothing_retries_at_18_and_next_morning_then_is_missed_and_told(): void
    {
        $u = $this->person();
        $this->fund($u, '100');
        $s = $this->make($u, $this->payee($u));

        Runner::tick();
        $run = ScheduledPaymentRun::first();
        $this->assertSame('pending', $run->status);
        $this->assertSame(1, $run->attempts);
        $this->assertSame(0, RampOrder::where('destination_type', 'phone')->count());   // not partly paid, nothing quoted
        $this->assertSame(10000, $this->orders->walletBalance($u));
        $this->assertSame('2026-12-22 15:00:00', $run->next_attempt_at->toDateTimeString());   // 18:00 Nairobi

        $this->at('2026-12-22 14:00');
        Runner::tick();
        $this->assertSame(1, $run->fresh()->attempts);   // not before 18:00
        $this->at('2026-12-22 18:05');
        Runner::tick();
        $this->assertSame(2, $run->fresh()->attempts);
        $this->assertSame('2026-12-23 05:00:00', $run->fresh()->next_attempt_at->toDateTimeString());   // 08:00 next morning

        $this->at('2026-12-23 08:05');
        Runner::tick();
        $run = $run->fresh();
        $this->assertSame('missed', $run->status);
        $this->assertSame(3, $run->attempts);
        $this->assertSame(1, $s->fresh()->failure_count);
        $this->assertSame(10000, $this->orders->walletBalance($u));
        $this->assertTrue(collect($this->sms())->contains(fn ($m) => str_contains($m, 'did not go through') && str_contains($m, 'Landlord')));
        $this->assertNotNull($run->notified_at);
        $this->assertSame('2027-01-22', Schedules::nextDate($s->fresh())->toDateString());   // the next date still stands
    }

    public function test_money_arriving_before_the_retry_gets_it_paid(): void
    {
        $u = $this->person();
        $this->fund($u, '100');
        $this->make($u, $this->payee($u));
        Runner::tick();
        $this->fund($u, '2000');
        $this->at('2026-12-22 18:05');
        Runner::tick();
        Runner::tick();

        $this->assertSame('paid', ScheduledPaymentRun::first()->status);
        $this->assertSame(1, RampOrder::where('destination_type', 'phone')->where('status', 'paid')->count());
    }

    public function test_remind_me_notifies_with_a_link_and_pays_nothing(): void
    {
        $u = $this->person();
        $this->fund($u, '5000');
        $s = $this->make($u, $this->payee($u), ['mode' => 'remind_me', 'pin' => null]);

        Runner::tick();
        Runner::tick();

        $this->assertSame(0, RampOrder::where('destination_type', 'phone')->count());
        $this->assertSame(500000, $this->orders->walletBalance($u));
        $this->assertSame('reminded', ScheduledPaymentRun::first()->status);
        $msg = collect($this->sms())->first(fn ($m) => str_contains($m, 'due today'));
        $this->assertNotNull($msg);
        $this->assertStringContainsString('KES 500 rent to Landlord is due today', $msg);
        $this->assertStringContainsString('/pay/scheduled/'.$s->id.'/open', $msg);
        $this->assertSame(1, collect($this->sms())->filter(fn ($m) => str_contains($m, 'due today'))->count());   // once

        $this->actingAs($u)->get('/pay/scheduled/'.$s->id.'/open')->assertRedirect()->assertRedirectContains('panel=send');
    }

    public function test_a_frozen_account_pauses_every_schedule_and_pays_nothing(): void
    {
        $u = $this->person();
        $this->fund($u, '5000');
        $p = $this->payee($u);
        $a = $this->make($u, $p);
        $b = $this->make($u, $p, ['frequency' => 'weekly', 'mode' => 'remind_me', 'pin' => null]);
        $u->forceFill(['frozen_at' => now()])->save();

        Runner::tick();

        $this->assertSame('paused', $a->fresh()->status);
        $this->assertSame('paused', $b->fresh()->status);
        $this->assertSame('account_restricted', $a->fresh()->paused_reason);
        $this->assertSame(0, ScheduledPaymentRun::count());
        $this->assertSame(0, RampOrder::where('destination_type', 'phone')->count());
        $this->assertTrue(collect($this->sms())->contains(fn ($m) => str_contains($m, 'paused')));
        $this->assertSame(1, collect($this->sms())->filter(fn ($m) => str_contains($m, 'paused'))->count());   // one message for both
    }

    public function test_the_day_before_notice_says_the_gap_in_plain_words_and_waits_out_quiet_hours(): void
    {
        $u = $this->person();
        $this->fund($u, '9200');
        $s = $this->make($u, $this->payee($u), ['amount' => '15000', 'start_date' => '2026-12-23']);

        $this->at('2026-12-22 22:00');   // quiet hours
        Runner::tick();
        $this->assertSame(0, collect($this->sms())->filter(fn ($m) => str_contains($m, 'tomorrow'))->count());

        $this->at('2026-12-22 10:00');
        Runner::tick();
        Runner::tick();
        $notice = collect($this->sms())->filter(fn ($m) => str_contains($m, 'tomorrow'))->values();
        dump($notice->all());
        $this->assertCount(1, $notice);   // once
        $this->assertStringContainsString('KES 15,000 rent to Landlord tomorrow.', $notice[0]);
        $this->assertStringContainsString('Balance KES 9,200. Add KES 5,800 so it goes through.', $notice[0]);
        $this->assertMatchesRegularExpression('/^[\x{000A}\x{0020}-\x{007E}]*$/u', $notice[0]);
        $this->assertSame('2026-12-23', $s->fresh()->notified_for->toDateString());
    }

    public function test_a_payee_with_schedules_asks_before_it_goes_and_cancel_ends_them(): void
    {
        $u = $this->person();
        $p = $this->payee($u);
        $s = $this->make($u, $p);

        $this->actingAs($u)->deleteJson('/payees/'.$p->id)->assertStatus(409)->assertJsonPath('error', 'has_schedules');
        $this->assertNotNull(Payee::find($p->id));
        $this->actingAs($u)->deleteJson('/payees/'.$p->id.'?cancel_schedules=1')->assertOk();
        $this->assertNull(Payee::find($p->id));
        $this->assertSame('ended', $s->fresh()->status);
        $this->assertSame('Landlord', $s->fresh()->payee_name);
    }

    public function test_skip_pause_and_resume(): void
    {
        $u = $this->person();
        $s = $this->make($u, $this->payee($u), ['start_date' => '2026-12-25', 'frequency' => 'weekly']);
        Schedules::skip($s);
        $this->assertSame('2027-01-01', Schedules::nextDate($s->fresh())->toDateString());
        $this->assertSame('skipped', ScheduledPaymentRun::first()->status);
        Schedules::pause($s->fresh());
        Runner::tick();
        $this->assertSame('paused', $s->fresh()->status);
        Schedules::resume($s->fresh());
        $this->assertSame('active', $s->fresh()->status);
        $this->assertNotNull($s->fresh()->next_run_at);
    }

    public function test_upcoming_totals_and_shortfall(): void
    {
        $u = $this->person();
        $this->fund($u, '2000');
        $p = $this->payee($u);
        $this->make($u, $p, ['amount' => '1500', 'start_date' => '2026-12-24', 'frequency' => 'once']);
        $this->make($u, $p, ['amount' => '1000', 'start_date' => '2026-12-30', 'frequency' => 'once']);
        $this->make($u, $p, ['amount' => '900', 'start_date' => '2027-03-01', 'frequency' => 'once']);   // outside 30 days
        $up = Schedules::upcoming($u);
        $this->assertSame(2, $up['count']);
        $this->assertSame('2,500.00', $up['total']);
        $this->assertSame('500.00', $up['short_by']);
    }
}
