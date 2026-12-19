<?php

namespace Tests\Feature\Ramp;

use App\Models\Integration;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Support\Handle;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** SMS to customers through KenyaSMS as payments move: prompt, result, transfers; never in the way of money. */
class CustomerMessagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LedgerAccountSeeder::class);
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0]);
        Http::fake(['kenyasms.com/*' => Http::response(['success' => true, 'data' => ['message_id' => 'm1', 'status' => 'queued']], 201)]);
    }

    private function person(string $phone, string $name = 'Jane Wanjiru'): User
    {
        $u = User::factory()->create(['phone' => $phone, 'name' => $name]);
        $u->forceFill(['kyc_level' => 'basic'])->save();

        return $u;
    }

    private function smsTo(string $phone): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => str_contains($r->url(), '/sms/send') && $r['recipient'] === $phone)
            ->map(fn ($r) => $r['message'])->values()->all();
    }

    public function test_the_payer_gets_the_prompt_and_the_result_and_a_transfer_tells_both(): void
    {
        Integration::create(['provider' => 'kenyasms', 'enabled' => true, 'credentials' => ['api_url' => 'https://kenyasms.com/api/v1', 'api_key' => 'ks_live_x', 'sender_id' => 'SHARET']]);
        $orders = app(RampOrders::class);
        $jane = $this->person('0712345678');
        $o = $orders->confirm($orders->topUp($jane, '500'));
        while (! $o->final()) {
            $o = $orders->refresh($o);
        }

        $msgs = $this->smsTo('254712345678');
        $this->assertCount(2, $msgs);
        $this->assertStringContainsString('Hi Jane, please enter your M-PESA PIN to add KES 500.00 to your Sharet wallet.', $msgs[0]);
        $this->assertStringContainsString("Hi Jane, KES 500.00 is now in your Sharet wallet.\nCurrent balance: KES 500.00\nRef: ", $msgs[1]);
        $this->assertStringContainsString('Enjoy Sharet! Invite friends: localhost/j/'.$jane->fresh()->invite_code, $msgs[1]);
        foreach ($msgs as $m) {
            $this->assertMatchesRegularExpression('/^[\x{000A}\x{0020}-\x{007E}]*$/u', $m);   // standard SMS characters only
        }
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sms/send') && $r->hasHeader('Authorization', 'Bearer ks_live_x')
            && $r['sender_id'] === 'SHARETENT' && $r['message_type'] === 'transactional' && str_starts_with($r['idempotency_key'], 'sms:'));

        $juma = $this->person('0722333444', 'Juma Otieno');
        $orders->transfer($jane, '@'.Handle::for($juma), '200');
        $this->assertStringContainsString('Hi Jane, your transfer of KES 200.00 to Juma Otieno (@juma.otieno) was successful.', last($this->smsTo('254712345678')));
        $this->assertStringContainsString('Current balance: KES 300.00', last($this->smsTo('254712345678')));
        $this->assertSame('jane.wanjiru', $jane->fresh()->handle);   // one @name, never a second
        $this->assertSame(0, \App\Models\User::where('handle', 'jane.wanjiru2')->count());
        $this->assertStringContainsString("Hi Juma, you have received KES 200.00 from @jane.wanjiru.\nCurrent balance: KES 200.00", last($this->smsTo('254722333444')));
    }

    public function test_without_kenyasms_set_up_payments_carry_on_silently(): void
    {
        $orders = app(RampOrders::class);
        $o = $orders->confirm($orders->topUp($this->person('0712345678'), '500'));
        $this->assertSame('collecting', $o->status);
        Http::assertNothingSent();
    }

    public function test_money_paid_to_their_own_account_number_is_texted_to_them_with_the_balance_even_when_the_payer_is_hidden(): void
    {
        Integration::create(['provider' => 'kenyasms', 'enabled' => true, 'credentials' => ['api_url' => 'https://kenyasms.com/api/v1', 'api_key' => 'ks_live_x', 'sender_id' => 'SHARET']]);
        $jane = $this->person('0712345678');
        $deposit = ['id' => 'DEPS1', 'status' => 'SUCCESS', 'provider' => 'MPESA-C2B', 'amount' => '900.00', 'charge' => '0.00', 'taxes' => '0.00',
            'phone_number' => hash('sha256', 'hidden'), 'narration' => 'Deposit via M-Pesa Paybill', 'provider_reference' => 'QTEST12345'];
        $o = app(RampOrders::class)->creditPaybill($jane, $deposit, \App\Integrations\RailResult::succeeded('QTEST12345'));
        $this->assertSame('paid', $o->fresh()->status);

        $sms = $this->smsTo('254712345678');
        $this->assertCount(1, $sms);
        $this->assertStringContainsString('Hi Jane', $sms[0]);
        $this->assertStringContainsString('is now in your Sharet wallet', $sms[0]);
        $this->assertStringContainsString('Current balance', $sms[0]);
        $this->assertStringNotContainsString('M-PESA PIN', implode(' ', $sms));   // no prompt exists for a paybill payment
    }
}
