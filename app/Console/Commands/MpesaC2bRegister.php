<?php

namespace App\Console\Commands;

use App\Integrations\Daraja\DarajaRail;
use App\Integrations\Rails;
use Illuminate\Console\Command;

/**
 * php artisan mpesa:c2b-register
 * Tells Safaricom where to post money paid straight to Sharet's paybill (C2B confirmation and validation URLs). Refused
 * while C2B is paused on Payment rails (you decided, 1 Dec: paused until Sharet has one account with Safaricom).
 */
class MpesaC2bRegister extends Command
{
    protected $signature = 'mpesa:c2b-register {--show : print the URLs only}';

    protected $description = "Register Sharet's paybill C2B URLs with Safaricom (only once C2B is switched on)";

    public function handle(DarajaRail $daraja): int
    {
        $token = DarajaRail::callbackToken();
        $urls = ['ConfirmationURL' => route('rails.daraja.c2b.confirmation', $token), 'ValidationURL' => route('rails.daraja.c2b.validation', $token)];
        if ($this->option('show')) {
            $this->line(json_encode($urls, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if (! Rails::c2bOn()) {
            $this->error('Direct payments to the paybill (C2B) are paused on Payment rails. Switch them on first.');

            return self::FAILURE;
        }
        [$c, $base] = $daraja->connection();
        $res = $daraja->http($base)->post('/mpesa/c2b/v2/registerurl', ['ShortCode' => $c['shortcode'], 'ResponseType' => 'Completed'] + $urls);
        $this->line('Safaricom: HTTP '.$res->status().' '.$res->body());
        \App\Security\Lockdown::log('mpesa c2b urls registered', ['shortcode' => $c['shortcode'], 'status' => $res->status()]);

        return $res->successful() ? self::SUCCESS : self::FAILURE;
    }
}
