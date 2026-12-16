<?php

namespace Tests\Feature;

use App\Mail\SharetMail;
use App\Models\MessageLog;
use App\Models\User;
use App\Support\MessageTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SmsFallbackTest extends TestCase
{
    use RefreshDatabase;

    private function failed(string $kind = 'sms:x:paid', array $meta = ['text' => "Hi Amina, you have received KES 500.\nRef: SHR1"]): MessageLog
    {
        return MessageLog::create(['channel' => 'sms', 'to' => '254788123456', 'kind' => $kind, 'preview' => 'Hi', 'status' => 'failed',
            'error' => 'NETWORK_NOT_REGISTERED', 'triggered_at' => now()->subMinutes(5), 'meta' => $meta]);
    }

    private function amina(): User
    {
        return User::factory()->create(['name' => 'Amina Wanjiru', 'email' => 'amina@example.com', 'phone' => '0788123456']);
    }

    public function test_a_refused_sms_goes_by_email_once(): void
    {
        Mail::fake();
        $this->amina();
        $log = $this->failed();

        $this->assertSame(1, MessageTracking::fallbackFailedSms());
        Mail::assertSent(SharetMail::class, fn ($m) => $m->hasTo('amina@example.com') && in_array('Hi Amina, you have received KES 500.', $m->data['lines'], true));
        $this->assertNull($log->fresh()->meta['text']);   // the text is not kept once handled
        $this->assertSame(0, MessageTracking::fallbackFailedSms());   // never twice
        Mail::assertSentCount(1);
    }

    public function test_no_email_when_they_already_had_one_or_for_sign_in_codes_or_strangers(): void
    {
        Mail::fake();
        $this->amina();
        MessageLog::create(['channel' => 'email', 'to' => 'amina@example.com', 'kind' => 'Receipt', 'triggered_at' => now()->subMinutes(4)]);
        $this->failed();
        $this->failed('2fa:1:1');
        MessageLog::create(['channel' => 'sms', 'to' => '254711000000', 'kind' => 'request:1:0', 'status' => 'failed', 'triggered_at' => now()->subMinutes(5), 'meta' => ['text' => 'Hi']]);

        $this->assertSame(0, MessageTracking::fallbackFailedSms());
        Mail::assertNothingSent();
    }

    public function test_a_fresh_failure_waits_for_the_email_that_follows_it(): void
    {
        Mail::fake();
        $this->amina();
        $this->failed()->forceFill(['triggered_at' => now()->subSeconds(30)])->save();

        $this->assertSame(0, MessageTracking::fallbackFailedSms());
        Mail::assertNothingSent();
    }
}
