<?php

namespace App\Console\Commands;

use App\Integrations\Cloud9\Cloud9Rail;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * php artisan ledger:fund 1160 50,000 --note="Owner deposit to Cloud9, M-PESA QK12AB34CD"
 * Records Sharet's own money put into a rail account (owner funds, 3100 → the rail), e.g. the KES you fund the Cloud9
 * wallet with so payouts can leave before customers have paid anything in. Payouts reserve against the rail's balance
 * in the books, so until this is recorded every payout says "float is low".
 * --withdraw records the opposite: owner funds taken back out of the rail; amount = what the owner received, and
 * --charge = what the rail charged on top (booked as Sharet's cost: Cloud9 5130, M-PESA 5100), so the rail drops by both.
 * For Cloud9 (1160) the books may never show more than Cloud9 itself holds: the live balance is read first.
 */
class LedgerFund extends Command
{
    protected $signature = 'ledger:fund {account : rail account code, e.g. 1160} {amount : e.g. 50,000} {--note= : where and how the money was sent} {--by= : staff user id} {--withdraw : owner funds taken back out} {--charge=0 : with --withdraw, what the rail charged on top} {--force : skip the Cloud9 balance check}';

    protected $description = 'Record owner funds put into (or taken out of) a rail account, e.g. funding the Cloud9 wallet';

    public function handle(Ledger $ledger): int
    {
        $code = (string) $this->argument('account');
        if ((config("ledger.accounts.$code.book") ?? null) !== 'rail') {
            $this->error("$code is not a rail account (see config/ledger.php).");

            return self::FAILURE;
        }
        $cents = Money::cents($this->argument('amount'));
        if ($cents <= 0) {
            $this->error('The amount must be more than 0.');

            return self::FAILURE;
        }
        $rail = $ledger->account($code);
        $charge = $this->option('withdraw') ? Money::cents((string) ($this->option('charge') ?: '0')) : 0;
        $chargeAccount = LedgerFloat::CHARGE_ACCOUNTS[$code] ?? '5130';
        $after = $rail->fresh()->natural() + ($this->option('withdraw') ? -($cents + $charge) : $cents);

        if ($code === '1160' && ! $this->option('withdraw') && ! $this->option('force')) {
            try {
                $c = app(Cloud9Rail::class);
                $wallet = collect((array) $c->http()->get('wallets/')->throw()->json('results'))->firstWhere('wallet_id', $c->mainWalletId());
                $held = Money::cents((string) ($wallet['current_balance'] ?? '0'));
            } catch (\Throwable $e) {
                $this->error('Could not read the Cloud9 balance ('.$e->getMessage().'). Check the key, or use --force.');

                return self::FAILURE;
            }
            $this->line('Cloud9 holds KES '.Money::format($held).' ('.($c->credentials()['environment'] ?? 'sandbox').'); the books would show KES '.Money::format($after).'.');
            if ($after > $held) {
                $this->error('That is more than Cloud9 holds: fund the Cloud9 wallet first, then record it.');

                return self::FAILURE;
            }
        }

        $memo = ($this->option('withdraw') ? 'Owner funds taken out of ' : 'Owner funds into ').$code.($charge ? ' · charge KES '.Money::format($charge).' ('.$chargeAccount.')' : '').($this->option('note') ? ' · '.$this->option('note') : '');
        try {
            $legs = $this->option('withdraw')
                ? array_values(array_filter([Ledger::debit($ledger->account('3100'), $cents),
                    $charge ? Ledger::debit($ledger->account($chargeAccount), $charge) : null, Ledger::credit($rail, $cents + $charge)]))
                : [Ledger::debit($rail, $cents), Ledger::credit($ledger->account('3100'), $cents)];
            $journal = $ledger->post('fund:'.Str::uuid(), $this->option('withdraw') ? 'owner_withdrawal' : 'owner_funding', $legs,
                ['memo' => $memo, 'created_by' => $this->option('by'), 'meta' => \App\Support\Provenance::capture(($code === '1160' ? \App\Support\Provenance::cloud9() : [])
                    + ['account' => $code, 'amount_cents' => $cents, 'charge_cents' => $charge ?: null, 'withdraw' => (bool) $this->option('withdraw'), 'note' => $this->option('note'), 'recorded_by_staff_id' => $this->option('by')])]);
        } catch (LedgerException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        \App\Security\Lockdown::log('ledger fund', ['account' => $code, 'cents' => $cents, 'withdraw' => (bool) $this->option('withdraw'), 'journal' => $journal->id]);
        $this->info('Recorded: '.$memo.' · KES '.Money::format($cents).' (journal '.$journal->id.'). '.$code.' now KES '.Money::format($rail->fresh()->natural()).'.');

        return self::SUCCESS;
    }
}
