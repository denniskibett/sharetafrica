<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SendsGreetings;
use App\Mail\SharetMail;
use App\Models\User;
use App\Support\Greeting;
use Illuminate\Console\Command;

/**
 * The Christmas greeting to every user (App\Support\Greeting says who).
 *
 *   emails:christmas                        how many people it would reach (nothing is sent)
 *   emails:christmas --test=me@example.com  one sample to that address; nothing is recorded
 *   emails:christmas --send                 really send, up to --limit; run it again for the rest
 *
 * Nobody gets it twice, whoever unsubscribed is skipped, and an email that failed is tried again on the next run.
 */
class EmailsChristmas extends Command
{
    use SendsGreetings;

    protected $signature = 'emails:christmas
        {--test= : Send one sample to this address only}
        {--send : Really send to the users}
        {--limit=200 : Most emails in one run}
        {--per-minute=20 : Sending pace (0 = no pause)}';

    protected $description = 'Send the Christmas greeting to every user (count first, then --test, then --send)';

    public function handle(): int
    {
        $audience = Greeting::audience(Greeting::CHRISTMAS);
        $total = $audience->count();
        $this->line(number_format($total).' verified people still to email.');

        if (! $this->option('test') && ! $this->option('send')) {
            $this->line('Nothing sent. Run with --test=<your email> to see it in your inbox, then --send.');

            return self::SUCCESS;
        }
        if ($to = $this->option('test')) {
            return $this->sample($to, [SharetMail::christmas(new User(['name' => 'Wanjiru']), Greeting::unsubscribeUrl(0))]);
        }

        return $this->sendToAll(Greeting::CHRISTMAS, fn (User $user, string $unsubscribe, string $seen) => SharetMail::christmas($user, $unsubscribe, $seen));
    }
}
