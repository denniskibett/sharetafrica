<?php

namespace Tests\Feature\Mobile;

use App\Models\BusinessMember;
use App\Models\Company;
use App\Models\Payee;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Security\Lockdown;
use App\Support\TransactionPin;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** v2.33: payments FOR Personal or one of the payer's businesses; fingerprint (quick pay / phone lock) for Savings and Scheduled. */
class ForBusinessBiometricTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE = 'android-test-0033';

    private User $u;

    private array $h;

    private Company $duka;

    private Company $shamba;

    private Company $others;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'rails.collect_only_for' => [], 'security.lockdown_file' => sys_get_temp_dir().'/for-lock-'.uniqid().'.json']);
        Lockdown::forget();
        $this->seed(LedgerAccountSeeder::class);
        $this->u = User::factory()->create(['phone' => '0712345678', 'name' => 'Juma Otieno', 'password' => bcrypt('Secret-pass-1')]);
        $this->u->forceFill(['kyc_level' => 'standard'])->save();
        TransactionPin::set($this->u, '4826');
        $token = $this->postJson('/api/mobile/v1/auth/login', ['identifier' => '0712345678', 'password' => 'Secret-pass-1', 'device_id' => self::DEVICE, 'platform' => 'android'])->assertCreated()->json('token');
        $this->h = ['Authorization' => "Bearer $token", 'X-Device-Id' => self::DEVICE];
        $o = app(RampOrders::class)->confirm(app(RampOrders::class)->topUp($this->u, '50000'));
        while (! $o->final()) {
            $o = app(RampOrders::class)->refresh($o);
        }
        $this->duka = Company::create(['name' => 'Duka Ltd', 'country' => 'KE', 'status' => true]);
        $this->shamba = Company::create(['name' => 'Shamba Co', 'country' => 'KE', 'status' => true]);
        $this->others = Company::create(['name' => 'Not Mine Ltd', 'country' => 'KE', 'status' => true]);
        BusinessMember::create(['company_id' => $this->duka->id, 'user_id' => $this->u->id, 'role' => 'owner']);
        BusinessMember::create(['company_id' => $this->shamba->id, 'user_id' => $this->u->id, 'role' => 'owner']);
    }

    private function money(string $n): array
    {
        return $this->h + ['Idempotency-Key' => 'key-'.$n.'-'.uniqid()];
    }

    private function pay(array $extra = [], string $phone = '0722000123', string $amount = '100'): string
    {
        $uuid = $this->postJson('/api/mobile/v1/quote', ['type' => 'phone', 'phone' => $phone, 'amount' => $amount] + $extra, $this->money('q'))->assertCreated()->json('order.uuid');
        $this->postJson("/api/mobile/v1/orders/$uuid/confirm", ['pin' => '4826'], $this->money('c'))->assertOk();
        for ($i = 0; $i < 5 && ! RampOrder::where('uuid', $uuid)->first()->final(); $i++) {
            $this->getJson("/api/mobile/v1/orders/$uuid", $this->h);
        }

        return $uuid;
    }

    public function test_quote_for_a_business_tags_the_order_and_a_stranger_business_is_refused(): void
    {
        $r = $this->postJson('/api/mobile/v1/quote', ['type' => 'phone', 'phone' => '0722000123', 'amount' => '100', 'for' => (string) $this->duka->id], $this->money('q'))->assertCreated();
        $r->assertJsonPath('order.tag', 'business')->assertJsonPath('order.for.id', $this->duka->id)->assertJsonPath('order.for.name', 'Duka Ltd');
        $this->assertSame($this->duka->id, RampOrder::where('uuid', $r->json('order.uuid'))->value('for_company_id'));

        $this->postJson('/api/mobile/v1/quote', ['type' => 'phone', 'phone' => '0722000123', 'amount' => '100', 'for' => $this->others->id], $this->money('q2'))->assertForbidden();
        $this->postJson('/api/mobile/v1/quote', ['type' => 'phone', 'phone' => '0722000123', 'amount' => '100', 'for' => 'abc'], $this->money('q3'))->assertStatus(422)->assertJsonValidationErrors('for');
        $p = $this->postJson('/api/mobile/v1/quote', ['type' => 'phone', 'phone' => '0722000123', 'amount' => '100', 'for' => 'personal'], $this->money('q4'))->assertCreated();
        $p->assertJsonPath('order.tag', 'personal')->assertJsonPath('order.for', null);
    }

    public function test_default_is_the_payees_choice_then_the_last_choice_then_personal(): void
    {
        $this->postJson('/api/mobile/v1/quote', ['type' => 'phone', 'phone' => '0733000111', 'amount' => '100'], $this->money('a'))->assertJsonPath('order.tag', 'personal');
        $payee = $this->postJson('/api/mobile/v1/payees', ['type' => 'phone', 'destination' => ['phone' => '0733000111'], 'name' => 'Stock supplier', 'for' => $this->shamba->id], $this->h)
            ->assertCreated()->assertJsonPath('for.id', $this->shamba->id)->assertJsonPath('tag', 'business')->json();
        $this->postJson('/api/mobile/v1/quote', ['type' => 'phone', 'phone' => '0733000111', 'amount' => '100'], $this->money('b'))->assertJsonPath('order.for.name', 'Shamba Co');
        $this->postJson('/api/mobile/v1/payees', ['type' => 'phone', 'destination' => ['phone' => '0733000111'], 'for' => $this->others->id], $this->h)->assertForbidden();
        $this->patchJson('/api/mobile/v1/payees/'.$payee['id'], ['for' => 'personal'], $this->h)->assertOk()->assertJsonPath('for', null)->assertJsonPath('tag', 'personal');
        // leaving the business: the remembered choice no longer applies
        Payee::find($payee['id'])->forceFill(['tag' => 'business', 'for_company_id' => $this->shamba->id])->save();
        BusinessMember::where('company_id', $this->shamba->id)->delete();
        $this->postJson('/api/mobile/v1/quote', ['type' => 'phone', 'phone' => '0733000111', 'amount' => '100'], $this->money('c'))->assertJsonPath('order.for', null);
    }

    public function test_retag_for_a_business_with_always_and_the_activity_filter_and_statement_are_per_business(): void
    {
        $a = $this->pay(['for' => $this->duka->id], '0722000111');
        $b = $this->pay(['for' => $this->shamba->id], '0722000222');
        $c = $this->pay([], '0722000333');

        $this->patchJson("/api/mobile/v1/orders/$c/tag", ['for' => $this->others->id], $this->h)->assertForbidden();
        $this->patchJson("/api/mobile/v1/orders/$c/tag", ['for' => $this->duka->id, 'always' => true], $this->h)->assertOk()->assertJsonPath('order.for.name', 'Duka Ltd');
        $this->assertSame($this->duka->id, Payee::where('user_id', $this->u->id)->where('type', 'phone')->first()->for_company_id);

        $ids = fn ($j) => collect($j['data'])->pluck('uuid')->sort()->values()->all();
        $duka = $this->getJson('/api/mobile/v1/activity?for='.$this->duka->id, $this->h)->assertOk()->json();
        $this->assertContains($a, $ids($duka));
        $this->assertContains($c, $ids($duka));
        $this->assertNotContains($b, $ids($duka));
        $this->getJson('/api/mobile/v1/activity?for='.$this->others->id, $this->h)->assertForbidden();

        $st = $this->getJson('/api/mobile/v1/statements/business?format=json&company='.$this->shamba->id, $this->h)->assertOk()->json();
        $this->assertSame(1, $st['count']);
        $this->assertSame('Shamba Co', $st['data'][0]['for']);
        $this->assertSame(2, $this->getJson('/api/mobile/v1/statements/business?format=json&company='.$this->duka->id, $this->h)->json('count'));
        $this->assertSame(3, $this->getJson('/api/mobile/v1/statements/business?format=json', $this->h)->json('count'));
        $this->getJson('/api/mobile/v1/statements/business?format=json&company='.$this->others->id, $this->h)->assertForbidden();
    }

    public function test_web_money_panel_review_has_the_for_selector_and_activity_chips(): void
    {
        $this->actingAs($this->u);
        $this->get('/dashboard')->assertOk()->assertSee('Who this payment is for', false);
        $this->get('/pay')->assertOk()->assertSee('Duka Ltd')->assertSee('Shamba Co')->assertDontSee('Not Mine Ltd');
        $r = $this->postJson('/pay/quote', ['type' => 'phone', 'phone' => '0722000123', 'amount' => '100', 'funding' => 'wallet', 'for' => (string) $this->duka->id])->assertOk();
        $r->assertJsonPath('order.for.name', 'Duka Ltd');
        $this->patchJson('/pay/'.$r->json('order.uuid').'/tag', ['for' => 'personal'])->assertOk()->assertJsonPath('order.for', null)->assertJsonPath('order.tag', 'personal');
        $this->postJson('/pay/quote', ['type' => 'phone', 'phone' => '0722000123', 'amount' => '100', 'funding' => 'wallet', 'for' => $this->others->id])->assertForbidden();
    }

    // ---------------------------------------------------------------- fingerprint

    private function quickPay(int $limit): void
    {
        $this->postJson('/api/mobile/v1/quick-pay', ['limit' => $limit, 'pin' => '4826'], $this->h)->assertOk();
    }

    public function test_savings_accepts_the_fingerprint_within_the_quick_pay_limit_and_the_pin_above_it(): void
    {
        $url = '/api/mobile/v1/budgets/savings/add';
        $this->postJson($url, ['amount' => '500', 'biometric' => true], $this->money('s0'))->assertStatus(422)->assertJsonValidationErrors('pin');   // no limit set
        $this->quickPay(1000);
        $this->postJson($url, ['amount' => '500', 'biometric' => true], $this->money('s1'))->assertCreated()->assertJsonPath('approved_with', 'quick_pay');
        $this->postJson($url, ['amount' => '2000', 'biometric' => true], $this->money('s2'))->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->postJson($url, ['amount' => '2000', 'pin' => '4826'], $this->money('s3'))->assertCreated()->assertJsonPath('approved_with', 'pin');
        $this->postJson($url, ['amount' => '100', 'pin' => '0000'], $this->money('s4'))->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->postJson('/api/mobile/v1/budgets/savings/withdraw', ['amount' => '300', 'biometric' => true], $this->money('s5'))->assertCreated()->assertJsonPath('approved_with', 'quick_pay');
        $this->postJson('/api/mobile/v1/budgets/savings/withdraw', ['amount' => '1500', 'biometric' => true], $this->money('s6'))->assertStatus(422);
        $this->assertSame('2,200.00', $this->getJson('/api/mobile/v1/budgets/savings', $this->h)->json('pot'));
    }

    public function test_savings_accepts_the_phone_lock_up_to_its_daily_cap(): void
    {
        $this->postJson('/api/mobile/v1/phone-lock', ['on' => true, 'pin' => '4826'], $this->h)->assertOk();
        config(['mobile.phone_lock_daily_max' => 100000]);   // KES 1,000 a day
        $url = '/api/mobile/v1/budgets/savings/add';
        $this->postJson($url, ['amount' => '600', 'biometric' => true], $this->money('p1'))->assertCreated()->assertJsonPath('approved_with', 'phone_lock');
        $this->postJson($url, ['amount' => '600', 'biometric' => true], $this->money('p2'))->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->postJson($url, ['amount' => '600', 'pin' => '4826'], $this->money('p3'))->assertCreated();
    }

    public function test_auto_pay_accepts_the_fingerprint_within_the_limit_and_needs_the_pin_above_it(): void
    {
        $payee = $this->postJson('/api/mobile/v1/payees', ['type' => 'phone', 'destination' => ['phone' => '0722910044'], 'name' => 'Landlord'], $this->h)->assertCreated()->json();
        $body = ['payee_id' => $payee['id'], 'frequency' => 'monthly_day', 'day' => 5, 'start_date' => now('Africa/Nairobi')->addDay()->toDateString(), 'mode' => 'auto_pay'];
        $this->quickPay(2000);

        $this->postJson('/api/mobile/v1/scheduled', $body + ['amount' => '1500', 'biometric' => true], $this->money('a'))->assertCreated()->assertJsonPath('approved_with', 'quick_pay');
        $this->postJson('/api/mobile/v1/scheduled', $body + ['amount' => '9000', 'biometric' => true], $this->money('b'))->assertStatus(422)->assertJsonValidationErrors('pin');
        $id = $this->postJson('/api/mobile/v1/scheduled', $body + ['amount' => '9000', 'pin' => '4826'], $this->money('c'))->assertCreated()->assertJsonPath('approved_with', 'pin')->json('schedule.id');

        // changing the amount of an auto-pay is approved the same way
        $this->patchJson("/api/mobile/v1/scheduled/$id", ['amount' => '9500', 'biometric' => true], $this->money('d'))->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->patchJson("/api/mobile/v1/scheduled/$id", ['amount' => '1800', 'biometric' => true], $this->money('e'))->assertOk()->assertJsonPath('approved_with', 'quick_pay')->assertJsonPath('schedule.amount', '1,800.00');
        // remind-me needs no approval at all
        $this->postJson('/api/mobile/v1/scheduled', ['mode' => 'remind_me', 'amount' => '9000'] + $body, $this->money('f'))->assertCreated()->assertJsonPath('approved_with', null);
    }
}
