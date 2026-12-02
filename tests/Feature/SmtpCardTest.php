<?php

namespace Tests\Feature;

use App\Services\Integrations;
use Tests\TestCase;

/** The SMTP card: this server's own mail service is used without STARTTLS on the loopback hop; any other host keeps TLS. */
class SmtpCardTest extends TestCase
{
    public function test_the_local_mail_service_skips_starttls_and_other_hosts_keep_it(): void
    {
        Integrations::useSmtp(['host' => '127.0.0.1', 'port' => '25', 'encryption' => '', 'from_address' => 'noreply@sharet.africa']);
        $this->assertFalse(config('mail.mailers.smtp.auto_tls'));
        $this->assertSame(25, config('mail.mailers.smtp.port'));
        Integrations::useSmtp(['host' => '127.0.0.1', 'port' => '25', 'username' => 'null', 'password' => 'null']);
        $this->assertNull(config('mail.mailers.smtp.username'));
        $this->assertNull(config('mail.mailers.smtp.password'));

        Integrations::useSmtp(['host' => 'mail.example.com', 'port' => '587', 'encryption' => 'tls', 'from_address' => 'noreply@sharet.africa']);
        $this->assertTrue(config('mail.mailers.smtp.auto_tls'));
    }
}
