<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The local-only "log in as" and role switcher: inert unless APP_ENV=local and DEV_LOGIN=true, absent in production. */
class DevLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_is_a_404_outside_local_even_with_the_flag_on(): void
    {
        config(['app.dev_login' => true]);
        $user = User::factory()->create();

        $this->get('/dev/roles')->assertNotFound();
        $this->get('/dev/login-as/'.$user->id)->assertNotFound();
        $this->assertGuest();
    }

    public function test_it_is_a_404_in_local_with_the_flag_off(): void
    {
        $this->app['env'] = 'local';
        config(['app.dev_login' => false]);
        $user = User::factory()->create();

        $this->get('/dev/login-as/'.$user->id)->assertNotFound();
        $this->assertGuest();
    }

    public function test_in_local_with_the_flag_on_it_signs_in_and_the_switcher_shows(): void
    {
        $this->app['env'] = 'local';
        config(['app.dev_login' => true]);
        $user = User::factory()->create(['onboarding_status' => 'active']);

        $this->get('/dev/roles')->assertOk()->assertSee('Switch role');
        $this->get('/dev/login-as/'.$user->email)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertSee('Switch role');
    }

    public function test_the_switcher_is_never_on_a_page_in_production(): void
    {
        $this->app['env'] = 'production';
        config(['app.dev_login' => true]);

        $this->get('/')->assertDontSee('Switch role');
        $this->assertFalse(\App\Support\DevLogin::routesLoaded());
        $this->assertFalse(\App\Support\DevLogin::enabled());
    }

    public function test_the_seeder_refuses_outside_local(): void
    {
        $this->artisan('dev:seed-roles')->expectsOutputToContain('runs only when APP_ENV=local')->assertFailed();
        $this->assertNull(User::where('email', 'sysadmin@sharet.africa')->first());
    }
}
