<?php

namespace App\Console\Commands;

use App\Support\KycRules;
use Illuminate\Console\Command;

/** Email staff about verifications waiting longer than config kyc.overdue_hours (once a day per case). Hourly. */
class KycOverdue extends Command
{
    protected $signature = 'kyc:overdue';

    protected $description = 'Alert staff about verifications waiting too long for a decision';

    public function handle(): int
    {
        foreach (KycRules::overdue() as $c) {
            $this->line($c['kind'].': '.$c['name'].' · waiting '.$c['since']->diffForHumans(null, true));
        }
        $this->info('Alerted staff about '.KycRules::alertOverdue().' case(s) not alerted today.');

        return self::SUCCESS;
    }
}
