<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class OpenSignupTest extends TestCase
{
    use RefreshDatabase;

    private function register(): User
    {
        $this->post('/register', ['name' => 'Joseph Kerekezi', 'email' => 'joseph@mail.co', 'phone' => '+254700000001',
            'password' => 'password', 'password_confirmation' => 'password']);

        return User::where('email', 'joseph@mail.co')->firstOrFail();
    }

    public function test_sign_up_open_goes_straight_to_setup(): void
    {
        config(['onboarding.open' => true]);
        $u = $this->register();
        $this->assertSame('invited', $u->onboarding_status);
        $this->assertNotNull($u->invited_at);
        // v2.29: no lane question at sign-up, everyone starts personal
        $this->actingAs($u)->get('/onboarding')->assertRedirect(route('onboarding.individual'));
        $this->assertSame('individual', $u->fresh()->intent);
        $this->assertSame('in_progress', $u->fresh()->onboarding_status);
    }

    public function test_sign_up_closed_waits_on_the_list(): void
    {
        config(['onboarding.open' => false]);
        $this->assertSame('waiting_list', $this->register()->onboarding_status);
    }

    public function test_everyone_waiting_is_invited_and_emailed_only_with_send(): void
    {
        $a = User::factory()->create(['onboarding_status' => 'waiting_list']);
        $b = User::factory()->create(['onboarding_status' => 'active']);
        $this->artisan('users:invite-waiting')->assertSuccessful();
        $this->assertSame('waiting_list', $a->fresh()->onboarding_status);
        $this->artisan('users:invite-waiting', ['--send' => true])->assertSuccessful();
        $this->assertSame('invited', $a->fresh()->onboarding_status);
        $this->assertSame('active', $b->fresh()->onboarding_status);
    }

    public function test_a_photo_that_did_not_arrive_in_full_gets_a_clear_message(): void
    {
        $u = User::factory()->create(['onboarding_status' => 'active']);
        $broken = new UploadedFile(tempnam(sys_get_temp_dir(), 'id'), 'id.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);
        $this->actingAs($u)->post('/profile/documents/id_front', ['file' => $broken], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'That photo did not arrive in full. Try again on a steadier connection, or retake it.');
    }
}
