<?php

namespace App\Console\Commands;

use App\Support\KycRules;
use Illuminate\Console\Command;

/** Remind unverified people to verify (up to three times). Does nothing until switched on in Verifications. Daily. */
class KycRemind extends Command
{
    protected $signature = 'kyc:remind {--dry : List who is due, send nothing}';

    protected $description = 'Send due verification reminders (only when switched on)';

    public function handle(): int
    {
        if ($this->option('dry')) {
            foreach (KycRules::unverified() as $u) {
                ($n = KycRules::dueReminder($u)) && $this->line("#{$n} → {$u->name} ({$u->onboarding_status})");
            }

            return self::SUCCESS;
        }
        if (! KycRules::remindersOn()) {
            $this->line('Reminders are off (Administration › Verifications).');

            return self::SUCCESS;
        }
        $this->info('Reminded '.KycRules::sendReminders().' people.');

        return self::SUCCESS;
    }
}
