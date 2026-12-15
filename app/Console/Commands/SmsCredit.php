<?php

namespace App\Console\Commands;

use App\Ledger\Ledger;
use Illuminate\Console\Command;

/** Record buying KenyaSMS credit: Dr 1170 prepaid SMS credit / Cr the account that paid (default 3100 owner funds). */
class SmsCredit extends Command
{
    protected $signature = 'sms:credit {shillings} {--from=3100 : Ledger account that paid (3100 owner funds by default)} {--reason= : What it was (receipt, M-PESA code)}';

    protected $description = 'Record KenyaSMS credit bought';

    public function handle(Ledger $ledger): int
    {
        $cents = (int) round((float) $this->argument('shillings') * 100);
        if ($cents <= 0 || strlen((string) $this->option('reason')) < 5) {
            $this->error('Give the amount and --reason (the receipt or M-PESA code).');

            return self::FAILURE;
        }
        $j = $ledger->post('sms-credit:'.now()->format('YmdHis').':'.$cents, 'sms_credit', [
            Ledger::debit($ledger->account('1170'), $cents), Ledger::credit($ledger->account((string) $this->option('from')), $cents),
        ], ['memo' => 'KenyaSMS credit · '.$this->option('reason')]);
        $this->info('Recorded KES '.number_format($cents / 100, 2).' of SMS credit ('.$j->uuid.').');

        return self::SUCCESS;
    }
}
