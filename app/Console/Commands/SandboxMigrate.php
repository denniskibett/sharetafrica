<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/** Create the business sandbox database (an SQLite file) and bring its tables level with live. Run by deploy. */
class SandboxMigrate extends Command
{
    protected $signature = 'sandbox:migrate';

    protected $description = 'Create or update the business sandbox database (same tables as live, play money)';

    public function handle(): int
    {
        \App\Sandbox\Sandbox::prepare();
        Artisan::call('migrate', ['--database' => \App\Sandbox\Sandbox::CONNECTION, '--force' => true]);
        $this->line(trim(Artisan::output()) ?: 'Sandbox tables are up to date.');

        return self::SUCCESS;
    }
}
