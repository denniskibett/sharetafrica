<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Kyc;
use App\Support\KycRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KycRulesTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $level = 'none', string $roleName = 'super_admin'): User
    {
        $u = User::factory()->create(['onboarding_status' => 'active', 'kyc_level' => $level]);
        $role = Role::findOrCreate($roleName, 'web');
        $role->givePermissionTo(Permission::findOrCreate('admin.users', 'web'));
        $u->assignRole($role);

        return $u;
    }

    public function test_unverified_staff_get_a_reminder_then_staff_pages_close_except_the_review_queue(): void
    {
        $staff = $this->staff(roleName: 'operations');
        config(['kyc.staff_from' => now('Africa/Nairobi')->addDays(3)->toDateString()]);
        $this->actingAs($staff)->get('/admin/businesses')->assertOk()->assertSee('Staff are verified like customers');

        config(['kyc.staff_from' => now('Africa/Nairobi')->subDay()->toDateString()]);
        $this->actingAs($staff)->get('/admin/businesses')->assertRedirect(route('profile.edit').'#verification');
        $this->actingAs($staff)->getJson('/admin/businesses')->assertForbidden();
        $this->actingAs($staff)->get('/admin/verifications')->assertOk();   // the queue never stops

        $staff->forceFill(['kyc_level' => 'basic'])->save();
        $this->actingAs($staff->fresh())->get('/admin/businesses')->assertOk()->assertDontSee('Staff are verified like customers');

        // super admins and sys admins never need to verify
        foreach (['super_admin', 'admin'] as $r) {
            $this->actingAs($this->staff(roleName: $r))->get('/admin/businesses')->assertOk()->assertDontSee('Staff are verified like customers');
        }
    }

    public function test_cases_waiting_over_a_day_alert_staff_once_a_day_and_show_on_verifications(): void
    {
        Mail::fake();
        $staff = $this->staff('basic');
        $person = User::factory()->create(['name' => 'Peter Otieno', 'onboarding_status' => 'active']);
        $person->forceFill(['kyc' => encrypt(['review' => ['status' => 'pending', 'at' => now()->subDays(16)->toIso8601String()]]), 'kyc_review' => 'pending'])->save();
        $fresh = User::factory()->create(['name' => 'Fresh Case']);
        $fresh->forceFill(['kyc' => encrypt(['review' => ['status' => 'pending', 'at' => now()->subHours(2)->toIso8601String()]]), 'kyc_review' => 'pending'])->save();

        $this->assertSame(['Peter Otieno'], KycRules::overdue()->pluck('name')->all());
        $this->assertSame(1, KycRules::alertOverdue());
        Mail::assertSent(\App\Mail\SharetMail::class, fn ($m) => $m->hasTo($staff->email) && $m->subjectLine === '1 verification is waiting for you');
        $this->assertSame(0, KycRules::alertOverdue());   // once a day

        $this->actingAs($staff)->get('/admin/verifications')->assertOk()->assertSee('Peter Otieno')->assertSee('waiting more than 24 hours');
    }

    public function test_reminders_stay_off_until_an_admin_switches_them_on_then_go_three_times_with_gaps(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['message_id' => 'm1']])]);
        config(['sms.driver' => 'kenyasms']);
        $staff = $this->staff('basic');
        $jane = User::factory()->create(['name' => 'Jane Wanjiru', 'onboarding_status' => 'invited', 'kyc_level' => 'none', 'phone' => '0712345678', 'email' => 'jane@mail.co']);
        User::factory()->create(['onboarding_status' => 'waiting_list', 'kyc_level' => 'none']);   // not invited yet: never reminded
        User::factory()->create(['onboarding_status' => 'active', 'kyc_level' => 'basic']);        // verified: never reminded

        $this->assertSame(0, KycRules::sendReminders());   // off by default
        $this->actingAs($staff)->get('/admin/verifications')->assertSee('Approve this wording and switch reminders on')->assertSee('Jane, finish setting up Sharet');
        $this->actingAs($staff)->post('/admin/verifications/reminders', ['state' => 'on'])->assertRedirect();
        $this->assertTrue(KycRules::remindersOn());

        $this->assertSame(1, KycRules::sendReminders());
        $this->assertSame(0, KycRules::sendReminders());   // the next one waits 2 days
        $this->travel(2)->days();
        $this->assertSame(1, KycRules::sendReminders());
        $this->travel(4)->days();
        $this->assertSame(1, KycRules::sendReminders());
        $this->travel(10)->days();
        $this->assertSame(0, KycRules::sendReminders());   // three at most
        $this->assertCount(3, $jane->fresh()->kyc_reminders);
    }

    public function test_accounts_without_a_role_get_one_from_their_onboarding_state(): void
    {
        $waiting = User::factory()->create(['onboarding_status' => 'waiting_list']);
        $active = User::factory()->create(['onboarding_status' => 'active', 'intent' => 'individual']);
        $merchant = User::factory()->create(['onboarding_status' => 'active', 'intent' => 'merchant']);

        $this->artisan('users:fix-roles')->assertSuccessful();
        $this->assertFalse($waiting->fresh()->hasAnyRole(['waiting_list']));   // listing only
        $this->artisan('users:fix-roles', ['--apply' => true])->assertSuccessful();
        $this->assertTrue($waiting->fresh()->hasRole('waiting_list'));
        $this->assertTrue($active->fresh()->hasRole('individual'));
        $this->assertTrue($merchant->fresh()->hasRole('merchant'));
    }

    public function test_waiting_time_counts_from_when_the_id_was_sent_not_from_the_last_change(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-19 10:00:00');
        $p = User::factory()->create(['name' => 'QA Vista']);
        $p->forceFill(['kyc' => encrypt(['review' => ['status' => 'pending', 'at' => '2026-11-20T17:39:23+00:00']]), 'kyc_review' => 'pending'])->save();
        $p->forceFill(['kyc_reminders' => ['2026-12-15T17:48:34+00:00']])->save();   // a reminder touched the row on 15 Dec

        $this->assertSame('2026-11-20', KycRules::submittedAt($p->fresh())->toDateString());
        $this->assertSame('4 weeks', KycRules::waited(KycRules::submittedAt($p->fresh())));
        $this->assertSame('4 days', KycRules::waited(\Illuminate\Support\Carbon::parse('2026-12-15 08:00')));

        $this->actingAs($this->staff('standard'))->get('/admin/verifications')->assertOk()
            ->assertSee('Sent 20 Nov', false)->assertSee('waiting 4 weeks')->assertDontSee('15 Dec');
    }
}
