<?php

namespace App\Console\Commands;

use App\Budgets\Savings;
use App\Schedules\Runner;
use Illuminate\Console\Command;

class SchedulesRun extends Command
{
    protected $signature = 'schedules:run';

    protected $description = 'Scheduled payments: day-before notices, due payments, retries, and savings reminders. Safe to run twice.';

    public function handle(): int
    {
        $r = Runner::tick();
        $r['savings_reminders'] = Savings::remindAll();
        $this->info(collect($r)->map(fn ($v, $k) => "$k=$v")->implode(' '));

        return self::SUCCESS;
    }
}
