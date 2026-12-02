<?php

namespace Tests\Feature;

use App\Integrations\Sms\Sms;
use App\Models\Integration;
use App\Models\MessageLog;
use App\Models\User;
use App\Support\MessageTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Every SMS and email keeps its two times: triggered, and delivered to the recipient. */
class MessageTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_sms_is_logged_when_triggered_and_marked_delivered_from_kenyasms_status(): void
    {
        Integration::create(['provider' => 'kenyasms', 'enabled' => true, 'credentials' => ['api_url' => 'https://kenyasms.com/api/v1', 'api_key' => 'ks', 'sender_id' => 'SHARETENT']]);
        Http::fake([
            'kenyasms.com/api/v1/sms/send' => Http::response(['success' => true, 'data' => ['message_id' => 'msg-1']]),
            'kenyasms.com/api/v1/sms/status/msg-1' => Http::sequence()->push(['data' => ['status' => 'sent']])->push(['data' => ['status' => 'delivered', 'delivered_at' => '2026-12-02T08:00:05+03:00']]),
        ]);
        $this->assertTrue(Sms::send('254717492048', "Hi Dennis · test\nline two", 'k1'));
        $log = MessageLog::sole();
        $this->assertSame(['sms', '254717492048', 'accepted', 'msg-1'], [$log->channel, $log->to, $log->status, $log->provider_id]);
        $this->assertNotNull($log->triggered_at);
        $this->assertSame('Hi Dennis - test | line two', $log->preview);   // what was really sent: plain SMS characters

        MessageTracking::checkSms();
        $this->assertSame('accepted', $log->fresh()->status);   // still on its way
        $this->travel(3)->minutes();
        MessageTracking::checkSms();
        $this->assertSame('delivered', $log->fresh()->status);
        $this->assertNotNull($log->fresh()->delivered_at);
    }

    public function test_an_email_is_logged_and_its_delivery_read_from_the_mail_log(): void
    {
        \Illuminate\Support\Facades\Mail::to('kibettdennis@gmail.com')->send(\App\Mail\SharetMail::test(User::factory()->make(['name' => 'Dennis Kibet']), 'tests'));
        $log = MessageLog::where('channel', 'email')->sole();
        $this->assertSame(['kibettdennis@gmail.com', 'accepted'], [$log->to, $log->status]);
        $log->forceFill(['provider_id' => '15BF4140BBB'])->save();   // the queue id the mail service gave it

        $mail = tempnam(sys_get_temp_dir(), 'maillog');
        file_put_contents($mail, implode("\n", [
            'Dec  2 07:59:14 ndoams postfix/cleanup[1]: 15BF4140BBB: message-id=<abc@sharet.africa>',
            'Dec  2 07:59:20 ndoams postfix/pipe[2]: 15BF4140BBB: to=<kibettdennis@gmail.com>, relay=spamassassin, delay=6.5, status=sent (delivered via spamassassin service)',
            'Dec  2 07:59:20 ndoams postfix/cleanup[1]: 7A820140BBB: message-id=<abc@sharet.africa>',
            'Dec  2 07:59:21 ndoams postfix/smtp[3]: 7A820140BBB: to=<kibettdennis@gmail.com>, relay=gmail-smtp-in.l.google.com[66.102.1.27]:25, delay=0.78, dsn=2.0.0, status=sent (250 2.0.0 OK  1796194761)',
        ])."\n");
        $this->assertSame(1, MessageTracking::checkEmail($mail));
        $this->assertSame('delivered', $log->fresh()->status);
        $this->assertSame('07:59:21', $log->fresh()->delivered_at->format('H:i:s'));
        $this->assertStringContainsString('gmail-smtp-in', $log->fresh()->meta['relay']);
    }

    public function test_staff_see_every_message_with_its_times_and_invite_links_are_short(): void
    {
        MessageLog::create(['channel' => 'sms', 'to' => '254717492048', 'preview' => 'Hi Dennis', 'status' => 'delivered', 'triggered_at' => now()->subMinute(), 'accepted_at' => now()->subMinute(), 'delivered_at' => now()]);
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->get('/admin/messages')->assertOk()->assertSee('Hi Dennis')->assertSee('Delivered');

        $dennis = User::factory()->create(['phone' => '0717492048', 'name' => 'Dennis Kibet']);
        $code = \App\Support\SmsText::inviteCode($dennis);
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{5}$/', $code);
        $this->assertSame($code, \App\Support\SmsText::inviteCode($dennis->fresh()));   // made once
        $this->assertSame("Enjoy Sharet! Invite friends: localhost/j/{$code}", \App\Support\SmsText::close($dennis));
        auth()->logout();
        $this->get('/j/'.strtolower($code))->assertRedirect(route('register'));
        $this->assertSame($dennis->id, session('invited_by'));
    }
}
