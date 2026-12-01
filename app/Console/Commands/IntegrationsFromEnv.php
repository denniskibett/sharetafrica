<?php

namespace App\Console\Commands;

use App\Models\Integration;
use Dotenv\Dotenv;
use Illuminate\Console\Command;

/**
 * Moves provider keys out of .env into the platform Integrations cards (encrypted in the database), so every key is
 * managed in one place, per company where a company has its own card. Fills only fields a card does not have yet:
 * nothing saved in Integrations is ever replaced. Never prints a value.
 *
 *   php artisan integrations:from-env          # copy into the cards, list the .env lines that are now unused
 *   php artisan integrations:from-env --strip  # also delete those lines from .env (a copy is kept beside it)
 *
 * Runs on every deploy (scripts/deploy.sh), so a key added to .env by mistake ends up on its card.
 */
class IntegrationsFromEnv extends Command
{
    protected $signature = 'integrations:from-env {--strip : Remove the moved and unused lines from .env (a dated copy is kept)}';

    protected $description = 'Move provider keys from .env into the Integrations cards';

    /** card => [card field => .env name]. */
    public const MAP = [
        'kenyasms' => ['api_key' => 'KENYASMS_KEY', 'api_url' => 'KENYASMS_URL'],
        'claude' => ['api_key' => 'ANTHROPIC_API_KEY', 'model' => 'ANTHROPIC_MODEL'],
        'google' => ['analytics_id' => 'GOOGLE_ANALYTICS_ID', 'maps_key' => 'GOOGLE_MAPS_KEY'],
        'smtp' => ['host' => 'MAIL_HOST', 'port' => 'MAIL_PORT', 'username' => 'MAIL_USERNAME', 'password' => 'MAIL_PASSWORD',
            'from_address' => 'MAIL_FROM_ADDRESS', 'from_name' => 'MAIL_FROM_NAME'],
    ];

    /** Read by nothing any more (the old M-PESA helper and SMS switches are gone): safe to delete. */
    public const UNUSED = ['KENYASMS_SENDER_ID', 'KENYASMS_DEFAULT_TYPE', 'KENYASMS_SANDBOX', 'SMS_DRIVER', 'SMS_SANDBOX', 'ANTHROPIC_TIMEOUT',
        'MPESA_CONSUMER_KEY', 'MPESA_CONSUMER_SECRET', 'MPESA_ENVIRONMENT', 'MPESA_SHORTCODE', 'MPESA_BUSINESS_SHORTCODE', 'MPESA_INITIATOR',
        'MPESA_INITIATOR_NAME', 'MPESA_INITIATOR_PASSWORD', 'MPESA_SECURITY_CREDENTIAL', 'MPESA_PASSKEY', 'SAFARICOM_PASSKEY', 'MPESA_CALLBACK_URL',
        'MPESA_B2C_SHORTCODE', 'B2C_CONSUMER_KEY', 'B2C_CONSUMER_SECRET', 'MAIL_SCHEME', 'MAIL_ENCRYPTION', 'MAIL_MAILER'];

    public function handle(): int
    {
        $path = base_path('.env');
        if (! is_file($path)) {
            $this->info('No .env file: nothing to move.');

            return self::SUCCESS;
        }
        $env = Dotenv::parse((string) file_get_contents($path));
        $removable = [];

        foreach (self::MAP as $provider => $fields) {
            $values = collect($fields)->map(fn ($name) => $env[$name] ?? null)->filter(fn ($v) => filled($v));
            if ($provider === 'smtp' && (blank($env['MAIL_HOST'] ?? null) || in_array($env['MAIL_MAILER'] ?? 'smtp', ['log', 'array'], true))) {
                $values = collect(); // .env sends no real mail: nothing to carry over
            }
            if ($provider === 'smtp' && $values->isNotEmpty()) {
                $scheme = strtolower((string) ($env['MAIL_ENCRYPTION'] ?? $env['MAIL_SCHEME'] ?? ''));
                $values['encryption'] = in_array($scheme, ['ssl', 'smtps'], true) ? 'ssl' : 'tls';
            }
            if ($provider === 'kenyasms' && $values->isNotEmpty()) {
                $values['sender_id'] = 'SHARETENT';
            }

            $card = Integration::whereNull('company_id')->where('provider', $provider)->first();
            $saved = $card?->credentials ?? [];
            $added = $values->reject(fn ($v, $field) => filled($saved[$field] ?? null));
            if ($added->isNotEmpty()) {
                $card ??= new Integration(['company_id' => null, 'provider' => $provider, 'enabled' => true]);
                $card->credentials = $saved + $added->all();
                $card->save();
                $this->line("  {$provider}: saved ".$added->keys()->implode(', ').' on the platform card');
            }

            // a .env line can go once its card holds a value for that field (whatever the .env said)
            $now = $card?->credentials ?? [];
            foreach ($fields as $field => $name) {
                if (array_key_exists($name, $env) && filled($now[$field] ?? null)) {
                    $removable[] = $name;
                }
            }
            if ($provider === 'smtp' && filled($now['host'] ?? null)) {
                $removable = [...$removable, ...array_intersect(['MAIL_SCHEME', 'MAIL_ENCRYPTION', 'MAIL_MAILER'], array_keys($env))];
            }
        }
        $removable = array_values(array_unique([...$removable, ...array_intersect(self::UNUSED, array_keys($env))]));
        // MAIL_FROM_* still name the sender when no SMTP card is saved; keep them unless the card has them
        $smtp = Integration::whereNull('company_id')->where('provider', 'smtp')->first()?->credentials ?? [];
        $removable = array_values(array_filter($removable, fn ($n) => ! in_array($n, ['MAIL_MAILER', 'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME'], true) || filled($smtp['host'] ?? null)));

        if (! $removable) {
            $this->info('.env holds no provider keys.');

            return self::SUCCESS;
        }
        if (! $this->option('strip')) {
            $this->info('These .env lines are no longer read and can be deleted ('.count($removable).'): '.implode(', ', $removable));
            $this->line('Run again with --strip to delete them (a dated copy of .env is kept).');

            return self::SUCCESS;
        }

        $copy = $path.'.before-keys-'.now()->format('Ymd-His');
        copy($path, $copy);
        @chmod($copy, 0600);
        $kept = collect(file($path))->reject(fn ($line) => preg_match('/^\s*(?:export\s+)?('.implode('|', array_map('preg_quote', $removable)).')\s*=/', $line));
        file_put_contents($path, $kept->implode(''));
        $this->info('Deleted '.count($removable).' lines from .env: '.implode(', ', $removable).'. Copy kept at '.basename($copy).' (delete it once all is well).');

        return self::SUCCESS;
    }
}
