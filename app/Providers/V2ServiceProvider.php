<?php

namespace App\Providers;

use App\Integrations\Contracts\IdReader;
use App\Integrations\IdReader\NullIdReader;
use App\Integrations\IdReader\TesseractIdReader;
use App\Ledger\Ledger;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Wires the v2 money platform (routes/v2.php, the ledger, its hourly check) without touching v1 files. */
class V2ServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Ledger::class);
        $this->app->singleton(IdReader::class, fn () => config('services.tesseract.reader') === 'tesseract' && TesseractIdReader::available()
            ? new TesseractIdReader : new NullIdReader);
    }

    public function boot(): void
    {
        Route::middleware('web')->group(base_path('routes/v2.php'));
        // Safaricom posts STK results here: no session or CSRF; the secret path segment is the guard
        Route::post('rails/daraja/callback/{token}', \App\Integrations\Daraja\DarajaCallbackController::class)
            ->middleware('throttle:120,1,rails-daraja-callback')->name('rails.daraja.callback');
        Route::post('rails/daraja/result/{token}', [\App\Integrations\Daraja\DarajaResultController::class, 'result'])
            ->middleware('throttle:120,1,rails-daraja-result')->name('rails.daraja.result');
        // Money paid straight to Sharet's paybill (C2B), once the URLs are registered: the secret path segment is the guard
        Route::post('rails/daraja/c2b/{token}/confirmation', [\App\Integrations\Daraja\DarajaC2bController::class, 'confirmation'])
            ->middleware('throttle:240,1,rails-daraja-c2b')->name('rails.daraja.c2b.confirmation');
        Route::post('rails/daraja/c2b/{token}/validation', [\App\Integrations\Daraja\DarajaC2bController::class, 'validation'])
            ->middleware('throttle:240,1,rails-daraja-c2b')->name('rails.daraja.c2b.validation');
        // Cloud9 posts PAYIN and PAYOUT webhooks here: the X-Cloud9-Callback-Secret header is the guard
        Route::post('rails/cloud9/callback', \App\Integrations\Cloud9\Cloud9CallbackController::class)
            ->middleware('throttle:240,1,rails-cloud9-callback')->name('rails.cloud9.callback');
        Route::post('rails/daraja/timeout/{token}', [\App\Integrations\Daraja\DarajaResultController::class, 'timeout'])
            ->middleware('throttle:120,1,rails-daraja-timeout')->name('rails.daraja.timeout');

        // Every email's two times: triggered and delivered (App\Support\MessageTracking)
        // The business sandbox never emails anyone: returning false cancels the message (before it is tracked)
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, fn () => \App\Sandbox\Sandbox::active() ? false : null);
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, [\App\Support\MessageTracking::class, 'emailSending']);
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSent::class, [\App\Support\MessageTracking::class, 'emailSent']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            // Proof the cron runs at all (sharet:golive reads it)
            $schedule->call(fn () => @file_put_contents(\App\Console\Commands\SharetGoLive::heartbeatPath(), (string) time()))->everyMinute()->name('heartbeat');
            $schedule->command('ledger:check')->hourly()->withoutOverlapping();
            $schedule->command('ramp:resolve')->everyMinute()->withoutOverlapping();
            $schedule->command('recon:run')->dailyAt('00:30')->withoutOverlapping();
            // Cloud9's own records against the ledger, once Cloud9 is connected
            $schedule->command('recon:run --rail=cloud9')->dailyAt('00:40')->withoutOverlapping()
                ->when(fn () => filled(\App\Services\Integrations::credentials('cloud9')['api_key'] ?? null));
            // Cloud9's balance against the books, and low float, between reconciliations
            $schedule->command('cloud9:watch')->everyTenMinutes()->withoutOverlapping()
                ->when(fn () => filled(\App\Services\Integrations::credentials('cloud9')['api_key'] ?? null));
            // The queue (SMS, receipts, cashback): a short worker each minute that exits when it is empty, so nothing
            // long-lived holds memory on a small server; never two at once
            $schedule->command('queue:work --stop-when-empty --max-time=55 --tries=3 --memory=128 --sleep=1')->everyMinute()
                ->runInBackground()->withoutOverlapping(5)->name('queue:drain');
            // Day-long figures are kept 6 hours; expired cache files are cleared every 6 hours
            $schedule->call(fn () => \App\Support\DayCache::pruneFiles())->everySixHours()->name('cache:prune-files')->withoutOverlapping();
            // When each SMS and email reached its recipient: KenyaSMS's status, and the mail log
            $schedule->call(function () {
                \App\Support\MessageTracking::checkSms();
                \App\Support\MessageTracking::checkEmail();
                \App\Support\MessageTracking::fallbackFailedSms();   // a refused or undelivered SMS goes by email
            })->everyTwoMinutes()->name('messages:track')->withoutOverlapping();
            // Every rail against Sharet's rate: a negative margin is flagged to negotiate with that rail
            $schedule->call(fn () => \App\Ramp\RailMargins::check())->dailyAt('08:15')->timezone('Africa/Nairobi')->name('rails:margins')->withoutOverlapping();
            // Referral cashback earned yesterday goes into each inviter's wallet: one credit, one activity line
            $schedule->call(fn () => \App\Referrals\Referrals::pay())->dailyAt('07:00')->timezone('Africa/Nairobi')->name('referrals:pay')->withoutOverlapping();
            // Scheduled payments and savings reminders (v2.32): notices the day before, due payments at 08:00 Nairobi, retries at 18:00 and 08:00
            $schedule->command('schedules:run')->everyFifteenMinutes()->withoutOverlapping(10);
            $schedule->command('kyc:overdue')->hourlyAt(5)->withoutOverlapping();
            $schedule->command('kyc:remind')->dailyAt('10:00')->timezone('Africa/Nairobi')->withoutOverlapping();
            $schedule->command('db:backup')->dailyAt('01:30')->timezone('Africa/Nairobi')->withoutOverlapping();
        });
    }
}
