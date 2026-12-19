<?php

namespace Tests\Feature\Mobile;

use App\Models\Payee;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Security\Lockdown;
use App\Support\Payees;
use App\Support\TransactionPin;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** v2.32 over the mobile API and the web: schedules, budgets, savings, tags, Activity filters, business statement, payee detail. */
class ScheduledBudgetsApiTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE = 'android-test-0032';

    private User $u;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'rails.collect_only_for' => [], 'security.lockdown_file' => sys_get_temp_dir().'/sched-lock-'.uniqid().'.json']);
        Lockdown::forget();
        $this->seed(LedgerAccountSeeder::class);
        \Illuminate\Support\Facades\Http::fake(['kenyasms.com/*' => \Illuminate\Support\Facades\Http::response(['success' => true, 'data' => ['message_id' => 'm1', 'status' => 'queued']], 201)]);
        \App\Models\Integration::create(['provider' => 'kenyasms', 'enabled' => true, 'credentials' => ['api_url' => 'https://kenyasms.com/api/v1', 'api_key' => 'ks_live_x', 'sender_id' => 'SHARET']]);
        $this->u = User::factory()->create(['phone' => '0712345678', 'name' => 'Juma Otieno', 'password' => bcrypt('Secret-pass-1')]);
        $this->u->forceFill(['kyc_level' => 'standard'])->save();
        TransactionPin::set($this->u, '4826');
        $token = $this->postJson('/api/mobile/v1/auth/login', ['identifier' => '0712345678', 'password' => 'Secret-pass-1', 'device_id' => self::DEVICE, 'platform' => 'android'])->assertCreated()->json('token');
        $this->h = ['Authorization' => "Bearer $token", 'X-Device-Id' => self::DEVICE];
        $o = app(RampOrders::class)->confirm(app(RampOrders::class)->topUp($this->u, '50000'));
        while (! $o->final()) {
            $o = app(RampOrders::class)->refresh($o);
        }
    }

    private function money(string $n): array
    {
        return $this->h + ['Idempotency-Key' => 'key-'.$n.'-'.uniqid()];
    }

    private function paid(string $amount, array $extra = [], string $phone = '0722000123'): array
    {
        $q = $this->postJson('/api/mobile/v1/quote', ['type' => 'phone', 'phone' => $phone, 'amount' => $amount] + $extra, $this->money('q'))->assertCreated();
        $uuid = $q->json('order.uuid');
        $this->postJson("/api/mobile/v1/orders/$uuid/confirm", ['pin' => '4826'], $this->money('c'))->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $order = $this->getJson("/api/mobile/v1/orders/$uuid", $this->h)->json('order');
            if ($order['final']) {
                return $order;
            }
        }

        return $order;
    }

    public function test_schedule_endpoints_create_list_update_pause_skip_delete(): void
    {
        $payee = $this->postJson('/api/mobile/v1/payees', ['type' => 'phone', 'destination' => ['phone' => '0722910044'], 'name' => 'Landlord', 'category' => 'Rent'], $this->h)->assertCreated()->json();
        $body = ['payee_id' => $payee['id'], 'amount' => '15000', 'frequency' => 'monthly_day', 'day' => 31, 'start_date' => now('Africa/Nairobi')->addDay()->toDateString(), 'mode' => 'auto_pay'];

        $this->postJson('/api/mobile/v1/scheduled', $body + ['pin' => '4826'], $this->h)->assertStatus(428);   // money route: Idempotency-Key
        $this->postJson('/api/mobile/v1/scheduled', $body, $this->money('s'))->assertStatus(422)->assertJsonValidationErrors('pin');
        $id = $this->postJson('/api/mobile/v1/scheduled', $body + ['pin' => '4826'], $this->money('s'))->assertCreated()
            ->assertJsonPath('schedule.mode', 'auto_pay')->assertJsonPath('schedule.payee', 'Landlord')->assertJsonPath('schedule.amount', '15,000.00')->json('schedule.id');

        $list = $this->getJson('/api/mobile/v1/scheduled', $this->h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('upcoming.count', 1)->json();
        $this->assertSame('15,000.00', $list['upcoming']['total']);
        $this->assertNull($list['upcoming']['short_by']);   // the wallet holds 50,000
        $this->getJson('/api/mobile/v1/scheduled/upcoming?days=30', $this->h)->assertOk()->assertJsonStructure(['items', 'total', 'balance', 'short_by']);

        $this->patchJson("/api/mobile/v1/scheduled/$id", ['amount' => '16000'], $this->money('u'))->assertStatus(422)->assertJsonValidationErrors('pin');   // changing an auto-pay's amount asks for the PIN again
        $this->patchJson("/api/mobile/v1/scheduled/$id", ['amount' => '16000', 'pin' => '4826'], $this->money('u'))->assertOk()->assertJsonPath('schedule.amount', '16,000.00');
        $this->postJson("/api/mobile/v1/scheduled/$id/pause", [], $this->h)->assertOk()->assertJsonPath('schedule.status', 'paused');
        $this->postJson("/api/mobile/v1/scheduled/$id/resume", [], $this->h)->assertOk()->assertJsonPath('schedule.status', 'active');
        $this->postJson("/api/mobile/v1/scheduled/$id/skip", [], $this->h)->assertOk();
        $this->deleteJson("/api/mobile/v1/scheduled/$id", [], $this->h)->assertOk();
        $this->getJson('/api/mobile/v1/scheduled', $this->h)->assertJsonCount(0, 'data');
    }

    public function test_budget_and_savings_endpoints(): void
    {
        $this->getJson('/api/mobile/v1/budgets', $this->h)->assertOk()->assertJsonCount(4, 'budgets')->assertJsonPath('budgets.0.kind', 'fun')
            ->assertJsonPath('note', 'Budgets are for your own tracking. Sharet does not block payments when you go over.');
        $this->patchJson('/api/mobile/v1/budgets/monthly', ['amount' => '40000'], $this->h)->assertOk();
        $this->patchJson('/api/mobile/v1/budgets/nonsense', ['amount' => '1'], $this->h)->assertNotFound();

        $this->postJson('/api/mobile/v1/budgets/savings/add', ['amount' => '3000', 'pin' => '4826'], $this->h)->assertStatus(428);
        $this->postJson('/api/mobile/v1/budgets/savings/add', ['amount' => '3000', 'pin' => '0000'], $this->money('a'))->assertStatus(422);
        $this->postJson('/api/mobile/v1/budgets/savings/add', ['amount' => '3000', 'pin' => '4826'], $this->money('a'))->assertCreated()->assertJsonPath('pot', '3,000.00')->assertJsonPath('wallet', '47,000.00');
        $this->postJson('/api/mobile/v1/budgets/savings/withdraw', ['amount' => '500', 'pin' => '4826'], $this->money('w'))->assertCreated()->assertJsonPath('pot', '2,500.00');
        $this->postJson('/api/mobile/v1/budgets/savings/withdraw', ['amount' => '9999', 'pin' => '4826'], $this->money('w'))->assertStatus(422);
        $this->postJson('/api/mobile/v1/budgets/savings/round-ups', ['enabled' => true], $this->h)->assertOk()->assertJsonPath('round_ups', true);
        $this->postJson('/api/mobile/v1/budgets/savings/reminders', ['rhythm' => 'weekly'], $this->h)->assertOk()->assertJsonPath('rhythm', 'weekly');
        $this->getJson('/api/mobile/v1/budgets/savings', $this->h)->assertOk()->assertJsonPath('pot', '2,500.00')->assertJsonPath('round_ups', true)->assertJsonCount(2, 'moves');
        $this->getJson('/api/mobile/v1/budgets/recap', $this->h)->assertOk()->assertJsonStructure(['month', 'spent', 'top_categories', 'budgets_on_track', 'saved']);
        // the app's balance excludes the pot, and Home's summary shows it under the balance
        $this->assertSame('47,500.00', $this->getJson('/api/mobile/v1/me', $this->h)->json('wallet.balance'));
        $this->getJson('/api/mobile/v1/budgets/summary', $this->h)->assertOk()->assertJsonPath('available', '47,500.00')->assertJsonPath('savings', '2,500.00')
            ->assertJsonPath('savings_line', '+ KES 2,500 in Savings')->assertJsonCount(4, 'rings')->assertJsonPath('next_scheduled', null)
            ->assertJsonStructure(['month_label', 'days_left', 'rings' => [['kind', 'name', 'percent', 'state', 'set', 'line']]]);
    }

    public function test_tags_default_from_the_payee_can_be_chosen_and_retagged_with_always(): void
    {
        $this->postJson('/api/mobile/v1/payees', ['type' => 'phone', 'destination' => ['phone' => '0722000123'], 'name' => 'Stock supplier', 'category' => 'Stock', 'tag' => 'business'], $this->h)->assertCreated();
        $o = $this->paid('200');
        $this->assertSame('business', $o['tag']);
        $this->assertSame('Stock', $o['category']);
        // chosen at quote
        $o2 = $this->paid('300', ['tag' => 'personal', 'category' => 'Family'], '0733555111');
        $this->assertSame(['personal', 'Family'], [$o2['tag'], $o2['category']]);
        // the last choice for that destination carries to the next payment
        $o3 = $this->paid('150', [], '0733555111');
        $this->assertSame(['personal', 'Family'], [$o3['tag'], $o3['category']]);

        $this->patchJson("/api/mobile/v1/orders/{$o2['uuid']}/tag", ['tag' => 'business', 'always' => true], $this->h)->assertOk()->assertJsonPath('order.tag', 'business');
        $this->assertSame('business', Payee::where('user_id', $this->u->id)->where('dest_key', '254733555111')->value('tag'));   // created and tagged
        $this->assertSame('business', $this->paid('120', [], '0733555111')['tag']);
        $this->patchJson("/api/mobile/v1/orders/{$o2['uuid']}/tag", [], $this->h)->assertStatus(422);
        $this->patchJson('/api/mobile/v1/orders/'.\Illuminate\Support\Str::uuid().'/tag', ['tag' => 'business'], $this->h)->assertNotFound();
    }

    public function test_activity_filters_on_the_app_and_the_web(): void
    {
        $this->paid('200', ['tag' => 'business', 'category' => 'Stock']);
        $this->paid('300', ['tag' => 'personal', 'category' => 'Food'], '0733555111');
        $this->paid('400', ['tag' => 'business', 'category' => 'Rent'], '0744666222');
        $titles = fn ($r) => collect($r->json('data'))->where('flow', 'out')->count();

        $this->assertSame(2, $titles($this->getJson('/api/mobile/v1/activity?tag=business', $this->h)));
        $this->assertSame(1, $titles($this->getJson('/api/mobile/v1/activity?tag=personal', $this->h)));   // money in (the top-up) is personal too
        $this->assertSame(1, $titles($this->getJson('/api/mobile/v1/activity?category=Rent', $this->h)));
        $this->assertSame(0, $titles($this->getJson('/api/mobile/v1/activity?from='.now('Africa/Nairobi')->addDay()->toDateString(), $this->h)));
        $this->assertSame(3, $titles($this->getJson('/api/mobile/v1/activity?from='.now('Africa/Nairobi')->toDateString().'&to='.now('Africa/Nairobi')->toDateString(), $this->h)));

        $web = $this->actingAs($this->u)->getJson('/pay?tag=business&category=Stock')->assertOk();
        $this->assertCount(1, $web->json('data'));
        $this->actingAs($this->u)->get('/pay')->assertOk()->assertSee('Export business statement')->assertSee('Any category');
    }

    public function test_the_business_statement_csv_and_pdf(): void
    {
        $this->paid('200', ['tag' => 'business', 'category' => 'Stock']);
        $this->paid('300', ['tag' => 'personal', 'category' => 'Food'], '0733555111');
        $this->paid('1200', ['tag' => 'business', 'category' => 'Rent'], '0744666222');   // pays a fee

        $csv = $this->get('/api/mobile/v1/statements/business?format=csv', $this->h)->assertOk();
        $text = $csv->streamedContent();
        $lines = array_values(array_filter(explode("\n", $text)));
        $this->assertCount(3, $lines);   // header + the two Business payments
        $this->assertStringContainsString('Fee (KES)', $lines[0]);
        $this->assertStringContainsString('Stock', $text);
        $this->assertStringNotContainsString('Food', $text);
        $this->assertMatchesRegularExpression('/SHU\w+/', $lines[1]);

        $this->get('/api/mobile/v1/statements/business?format=pdf', $this->h)->assertOk()->assertHeader('content-type', 'application/pdf');
        $json = $this->getJson('/api/mobile/v1/statements/business?format=json&month='.now('Africa/Nairobi')->format('Y-m'), $this->h)->assertOk()->json();
        $this->assertSame(2, $json['count']);
        $this->actingAs($this->u)->get('/pay/statement/business?format=csv')->assertOk();
        $this->getJson('/api/mobile/v1/statements/business?from=2020-01-01&to=2026-12-31&format=json', $this->h)->assertStatus(422);
    }

    public function test_payee_detail_with_totals_history_and_the_web_page(): void
    {
        $p = $this->postJson('/api/mobile/v1/payees', ['type' => 'phone', 'destination' => ['phone' => '0722910044'], 'name' => 'Landlord', 'category' => 'Rent'], $this->h)->assertCreated()->json();
        $this->paid('1000', [], '0722910044');
        $this->paid('2000', [], '0722910044');

        $d = $this->getJson('/api/mobile/v1/payees/'.$p['id'], $this->h)->assertOk()->assertJsonPath('name', 'Landlord')->assertJsonPath('month_total', '3,000.00')->assertJsonPath('year_total', '3,000.00')->json();
        $this->assertCount(2, $d['history']);
        $this->assertSame([], $d['schedules']);
        $this->getJson('/api/mobile/v1/payees/999999', $this->h)->assertNotFound();

        $this->actingAs($this->u)->get('/payees/'.$p['id'])->assertOk()->assertSee('Delete payee')->assertSee('Make recurring');
        $this->actingAs($this->u)->getJson('/payees/'.$p['id'])->assertOk()->assertJsonPath('month_total', '3,000.00');
    }

    public function test_the_new_web_pages_load_and_the_json_works(): void
    {
        $this->actingAs($this->u)->get('/pay/scheduled')->assertOk()->assertSee('Scheduled payments')->assertSee('Enter PIN and save', false);
        $this->actingAs($this->u)->get('/budgets')->assertOk()->assertSee('Budgets');
        $this->actingAs($this->u)->getJson('/budgets/data')->assertOk()->assertJsonCount(4, 'budgets');
        $this->actingAs($this->u)->getJson('/budgets/summary')->assertOk()->assertJsonStructure(['available', 'rings', 'next_scheduled']);
        $this->actingAs($this->u)->get('/pay')->assertOk()->assertSee('Scheduled payments')->assertSee('Budgets and Savings');   // the account menu links
        $this->actingAs($this->u)->postJson('/budgets/savings/add', ['amount' => '1000', 'pin' => '4826'])->assertCreated();
        $this->actingAs($this->u)->getJson('/pay/scheduled/data')->assertOk()->assertJsonStructure(['data', 'upcoming']);
    }
}
