<?php

namespace Tests\Feature;

use App\Ledger\Ledger;
use App\Models\MessageLog;
use App\Support\MessageTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmsCostTest extends TestCase
{
    use RefreshDatabase;

    private function sent(): MessageLog
    {
        return MessageLog::create(['channel' => 'sms', 'to' => '254712345678', 'kind' => 'receipt', 'preview' => 'Hi', 'status' => 'accepted',
            'provider_id' => 'm-1', 'triggered_at' => now()->subMinutes(5), 'accepted_at' => now()->subMinutes(5), 'meta' => ['parts' => 2]]);
    }

    private function kenyaSms(array $data): void
    {
        \App\Models\Integration::create(['provider' => 'kenyasms', 'enabled' => true, 'credentials' => ['api_url' => 'https://kenyasms.com/api/v1', 'api_key' => 'ks', 'sender_id' => 'SHARETENT']]);
        Http::fake(['*/sms/status/*' => Http::response(['success' => true, 'data' => $data])]);
    }

    public function test_a_completed_sms_is_delivered_and_its_cost_booked_once(): void
    {
        $this->kenyaSms(['status' => 'completed', 'delivered' => 1, 'failed' => 0, 'parts' => 2, 'cost' => 90]);
        $log = $this->sent();
        MessageTracking::checkSms();

        $log->refresh();
        $this->assertSame('delivered', $log->status);
        $ledger = app(Ledger::class);
        $this->assertSame(90, $ledger->account('5140')->fresh()->natural());
        $this->assertSame(-90, $ledger->account('1170')->fresh()->natural());

        \App\Support\SmsCost::book($log->fresh());   // again: nothing new
        $this->assertSame(90, $ledger->account('5140')->fresh()->natural());
        $this->artisan('ledger:check')->assertSuccessful();
    }

    public function test_sms_credit_bought_is_recorded(): void
    {
        $this->artisan('sms:credit', ['shillings' => 500, '--reason' => 'KenyaSMS top-up SKD12AB'])->assertSuccessful();
        $this->assertSame(50000, app(Ledger::class)->account('1170')->fresh()->natural());
        $this->artisan('sms:credit', ['shillings' => 500])->assertFailed();   // needs a reason
    }
}
