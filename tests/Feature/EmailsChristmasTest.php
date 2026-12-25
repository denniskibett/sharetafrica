<?php

namespace Tests\Feature;

use App\Mail\SharetMail;
use App\Models\User;
use App\Support\Greeting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class EmailsChristmasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function person(string $name, string $email, array $with = []): int
    {
        return User::factory()->create(['name' => $name, 'email' => $email])->forceFill($with)->saveQuietly() ? User::withTrashed()->where('email', $email)->value('id') : 0;
    }

    public function test_only_real_active_people_get_it_with_their_own_unsubscribe_link(): void
    {
        Mail::fake();
        $id = $this->person('Amina Wanjiru', 'amina@example.com');
        $this->person('On Waiting List', 'waiting@example.com', ['onboarding_status' => 'waiting_list']);
        $this->person('Not Verified', 'unverified@example.com', ['email_verified_at' => null]);
        $this->person('Shop Wallet', 'wallet@example.com', ['is_business_wallet' => true]);
        $this->person('Switched Off', 'off@example.com', ['status' => false]);
        $this->person('Frozen Person', 'frozen@example.com', ['frozen_at' => now()]);
        $this->person('Suspended Person', 'suspended@example.com', ['onboarding_status' => 'suspended']);
        $this->person('Deleted Person', 'deleted@example.com', ['deleted_at' => now()]);

        $this->artisan('emails:christmas', ['--send' => true, '--per-minute' => 0])->assertSuccessful();
        Mail::assertSentCount(2);
        Mail::assertSent(SharetMail::class, fn ($m) => $m->hasTo('waiting@example.com'));
        Mail::assertSent(SharetMail::class, function (SharetMail $m) use ($id) {
            if (! $m->hasTo('amina@example.com')) {
                return false;
            }
            $url = Greeting::unsubscribeUrl($id);
            $m->assertSeeInHtml('Merry Christmas, Amina<', false);
            $m->assertSeeInHtml(e($url), false);

            return $m->headers()->text['List-Unsubscribe'] === '<'.$url.'>';
        });
    }

    public function test_without_send_it_only_counts(): void
    {
        Mail::fake();
        $this->person('Amina Wanjiru', 'amina@example.com');
        $this->artisan('emails:christmas')->expectsOutputToContain('1 verified people still to email')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_the_test_option_sends_one_sample_and_records_nothing(): void
    {
        Mail::fake();
        $this->person('Amina Wanjiru', 'amina@example.com');
        $this->artisan('emails:christmas', ['--test' => 'me@example.com'])->assertSuccessful();
        Mail::assertSentCount(1);
        Mail::assertSent(SharetMail::class, fn ($m) => $m->hasTo('me@example.com'));
        $this->assertDatabaseCount('greeting_sends', 0);
        $this->get(Greeting::unsubscribeUrl(0))->assertOk();
        $this->post(Greeting::unsubscribeUrl(0))->assertOk();
        $this->assertDatabaseCount('email_opt_outs', 0);
    }

    public function test_a_second_run_emails_only_the_people_left(): void
    {
        Mail::fake();
        foreach (['a', 'b', 'c'] as $n) {
            $this->person('Person '.$n, $n.'@example.com');
        }
        $run = ['--send' => true, '--per-minute' => 0, '--limit' => 2];
        $this->artisan('emails:christmas', $run)->expectsOutputToContain('2 sent, 0 failed, 0 skipped (address not usable or unsubscribed), 1 still to email')->assertSuccessful();
        $this->artisan('emails:christmas', $run)->expectsOutputToContain('1 sent, 0 failed, 0 skipped (address not usable or unsubscribed), 0 still to email')->assertSuccessful();
        $this->artisan('emails:christmas', $run)->assertSuccessful();
        Mail::assertSentCount(3);
        foreach (['a', 'b', 'c'] as $n) {
            Mail::assertSent(SharetMail::class, fn ($m) => $m->hasTo($n.'@example.com'));
        }
    }

    public function test_a_failed_email_is_tried_again_next_time(): void
    {
        $id = $this->person('Amina Wanjiru', 'amina@example.com');
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('mail server down'));
        $this->artisan('emails:christmas', ['--send' => true, '--per-minute' => 0])->expectsOutputToContain('0 sent, 1 failed, 0 skipped (address not usable or unsubscribed), 1 still to email')->assertFailed();
        $this->assertDatabaseMissing('greeting_sends', ['user_id' => $id]);
    }

    public function test_it_refuses_to_send_when_mail_only_goes_to_the_log(): void
    {
        config(['mail.default' => 'log']);
        $this->person('Amina Wanjiru', 'amina@example.com');
        $this->artisan('emails:christmas', ['--send' => true, '--per-minute' => 0])->assertFailed();
        $this->assertDatabaseCount('greeting_sends', 0);
    }

    public function test_opening_the_link_changes_nothing_and_the_button_unsubscribes(): void
    {
        Mail::fake();
        $id = $this->person('Amina Wanjiru', 'amina@example.com');
        $url = Greeting::unsubscribeUrl($id);
        $this->get($url)->assertOk()->assertSee('Stop greeting emails?');
        $this->assertFalse(Greeting::optedOut('amina@example.com'));

        $this->post($url)->assertOk()->assertSee('unsubscribed');
        $this->assertTrue(Greeting::optedOut('Amina@Example.com'));
        $this->artisan('emails:christmas', ['--send' => true, '--per-minute' => 0])->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_a_mail_apps_one_click_button_works_and_a_changed_link_does_not(): void
    {
        $id = $this->person('Amina Wanjiru', 'amina@example.com');
        $other = $this->person('Brian Otieno', 'brian@example.com');
        $url = Greeting::unsubscribeUrl($id);
        $this->post(str_replace('/user/'.$id, '/user/'.$other, $url))->assertForbidden();
        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('Unsubscribed.');
        $this->assertDatabaseHas('email_opt_outs', ['email' => 'amina@example.com', 'via' => 'one-click']);
        $this->assertDatabaseCount('email_opt_outs', 1);
        $this->assertContains(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, Route::getRoutes()->getByName('email.unsubscribe.go')->excludedMiddleware());
    }
}
