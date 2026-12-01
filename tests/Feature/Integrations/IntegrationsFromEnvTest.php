<?php

namespace Tests\Feature\Integrations;

use App\Models\Integration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** integrations:from-env moves provider keys from .env into the platform cards and can strip them from .env. */
class IntegrationsFromEnvTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sharet-env-'.uniqid();
        mkdir($this->dir);
        file_put_contents($this->dir.'/.env', implode("\n", [
            'APP_NAME=Sharet',
            'KENYASMS_KEY=ks_from_env',
            'SMS_DRIVER=kenyasms',
            'ANTHROPIC_API_KEY=sk-ant-env',
            'MPESA_CONSUMER_KEY=old',
            'MAIL_MAILER=smtp',
            'MAIL_HOST=mail.sharet.africa',
            'MAIL_PORT=465',
            'MAIL_SCHEME=smtps',
            'MAIL_USERNAME=hello@sharet.africa',
            'MAIL_PASSWORD=mail-secret',
            'MAIL_FROM_ADDRESS=hello@sharet.africa',
            'DB_PASSWORD=db-secret',
        ])."\n");
        $this->app->setBasePath($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/.env*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    private function card(string $provider): array
    {
        return Integration::whereNull('company_id')->where('provider', $provider)->first()?->credentials ?? [];
    }

    public function test_keys_move_to_their_cards_without_replacing_saved_ones_and_values_are_never_printed(): void
    {
        Integration::create(['company_id' => null, 'provider' => 'claude', 'enabled' => true, 'credentials' => ['api_key' => 'sk-ant-card']]);

        $this->artisan('integrations:from-env')
            ->doesntExpectOutputToContain('ks_from_env')->doesntExpectOutputToContain('mail-secret')
            ->expectsOutputToContain('can be deleted')->assertSuccessful();

        $this->assertSame(['api_key' => 'ks_from_env', 'sender_id' => 'SHARETENT'], $this->card('kenyasms'));
        $this->assertSame('sk-ant-card', $this->card('claude')['api_key']); // already saved: kept
        $smtp = $this->card('smtp');
        $this->assertSame(['mail.sharet.africa', '465', 'mail-secret', 'ssl'], [$smtp['host'], $smtp['port'], $smtp['password'], $smtp['encryption']]);
        $this->assertStringContainsString('KENYASMS_KEY=ks_from_env', file_get_contents($this->dir.'/.env')); // not stripped without --strip
    }

    public function test_strip_deletes_moved_and_unused_lines_and_keeps_a_copy(): void
    {
        $this->artisan('integrations:from-env', ['--strip' => true])->assertSuccessful();

        $env = file_get_contents($this->dir.'/.env');
        foreach (['KENYASMS_KEY', 'SMS_DRIVER', 'ANTHROPIC_API_KEY', 'MPESA_CONSUMER_KEY', 'MAIL_PASSWORD', 'MAIL_HOST', 'MAIL_MAILER'] as $gone) {
            $this->assertStringNotContainsString($gone.'=', $env);
        }
        $this->assertStringContainsString('APP_NAME=Sharet', $env);
        $this->assertStringContainsString('DB_PASSWORD=db-secret', $env); // not a provider key: stays
        $this->assertCount(1, glob($this->dir.'/.env.before-keys-*'));

        $this->artisan('integrations:from-env')->expectsOutputToContain('.env holds no provider keys.')->assertSuccessful();
    }
}
