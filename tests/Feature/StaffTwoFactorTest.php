<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.staff_two_factor' => true]);
    }

    private function staff(string $role = 'admin', array $attrs = []): User
    {
        $u = User::factory()->create(['onboarding_status' => 'active', 'kyc_level' => 'basic'] + $attrs);
        $r = Role::findOrCreate($role, 'web');
        $r->givePermissionTo(Permission::findOrCreate('admin.users', 'web'));
        $u->assignRole($r);

        return $u;
    }

    public function test_the_code_matches_the_rfc_6238_reference(): void
    {
        // RFC 6238 test secret "12345678901234567890" (base32 GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ) at T=59 → 287082 (last 6 of 94287082)
        $this->assertSame('287082', TwoFactor::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59));
        $this->assertSame(32, strlen(TwoFactor::newSecret()));
    }

    public function test_staff_set_it_up_then_need_a_code_each_sign_in_and_customers_are_untouched(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff)->get('/admin/businesses')->assertRedirect(route('two-factor.setup'));
        $this->actingAs($staff)->get('/two-factor/setup')->assertOk()->assertSee('Set up two-step sign-in');
        $secret = session('two_factor_setup');

        $this->actingAs($staff)->post('/two-factor/setup', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($staff)->post('/two-factor/setup', ['code' => TwoFactor::code($secret)])->assertOk()->assertSee('Two-step sign-in is on');
        $this->assertTrue(TwoFactor::enabled($staff->fresh()));
        $this->actingAs($staff)->get('/admin/businesses')->assertOk();

        // a new sign-in (new session) asks for the code
        $this->flushSession();
        $this->actingAs($staff->fresh())->get('/admin/businesses')->assertRedirect(route('two-factor.challenge'));
        $this->actingAs($staff->fresh())->post('/two-factor', ['code' => '123456'])->assertSessionHasErrors('code');
        $this->actingAs($staff->fresh())->post('/two-factor', ['code' => TwoFactor::code($secret)])->assertRedirect();
        $this->actingAs($staff->fresh())->get('/admin/businesses')->assertOk();

        // a customer never sees any of it
        $customer = User::factory()->create(['onboarding_status' => 'active']);
        $this->actingAs($customer)->get('/profile/edit')->assertOk();
    }

    public function test_the_backup_code_goes_by_email_and_a_recovery_code_works_once(): void
    {
        Mail::fake();
        $staff = $this->staff();
        $codes = TwoFactor::confirm($staff, TwoFactor::newSecret());

        $this->actingAs($staff)->post('/two-factor/send')->assertSessionHas('status');
        $sent = null;
        Mail::assertSent(\App\Mail\SharetMail::class, function ($m) use ($staff, &$sent) {
            $sent = $m->data['heading'];

            return $m->hasTo($staff->email) && str_contains($m->subjectLine, 'staff sign-in code');
        });
        $this->assertTrue(TwoFactor::check($staff->fresh(), $sent));
        $this->assertFalse(TwoFactor::check($staff->fresh(), $sent));   // once

        $this->assertTrue(TwoFactor::check($staff->fresh(), $codes[0]));
        $this->assertFalse(TwoFactor::check($staff->fresh(), $codes[0]));
    }

    public function test_only_another_super_admin_can_reset_it(): void
    {
        $boss = $this->staff('super_admin');
        $other = $this->staff('support');
        TwoFactor::confirm($other, TwoFactor::newSecret());
        session([TwoFactor::SESSION => now()->timestamp]);

        $this->actingAs($other)->post("/users/{$boss->id}/two-factor/reset")->assertForbidden();
        $this->actingAs($boss)->post("/users/{$boss->id}/two-factor/reset")->assertForbidden();
        $this->actingAs($boss)->post("/users/{$other->id}/two-factor/reset")->assertRedirect();
        $this->assertFalse(TwoFactor::enabled($other->fresh()));
    }

    public function test_a_list_loading_in_the_background_says_why_and_never_becomes_the_page_to_return_to(): void
    {
        $u = $this->staff();
        $u->forceFill(['two_factor_secret' => encrypt(TwoFactor::newSecret()), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($u)->get('/dashboard');
        $this->getJson('/users?per_page=10')->assertForbidden()
            ->assertJsonPath('code', 'two_factor')->assertJsonPath('redirect', route('two-factor.challenge'));
        $this->assertNotSame(url('/users?per_page=10'), session('url.intended'));   // passing the code later lands on a page, not on raw data
        $this->get('/users')->assertRedirect(route('two-factor.challenge'));
        $this->assertSame(url('/users'), session('url.intended'));
    }
}
