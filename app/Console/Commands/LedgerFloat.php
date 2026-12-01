<?php

namespace App\Console\Commands;

use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * php artisan ledger:float 1160 1120 10,000 --charge=57 --note="Cloud9 B2B to our paybill, ref NLQ7TT03PB"
 * Records money moved between two of Sharet's own rail accounts: Cloud9 (1160) to the paybill's payout float (1120)
 * and back, or the paybill's working account (1110) to its utility account (1120). Do the move at the provider first,
 * then record it here, so the books match. Only rail (asset) accounts.
 *
 * `amount` is what ARRIVED. A move between rails costs a charge, taken from the sending rail on top: --charge books it
 * as Sharet's cost (Cloud9 sending: 5130 PSP charges; the paybill sending: 5100 M-PESA charges; --charge-account to
 * choose), so the sender's account drops by amount + charge, exactly as its statement shows. One journal, every line in it.
 *
 * Moving money BETWEEN rails (Cloud9 ↔ the paybill), done on the rails' own dashboards, never enters Sharet's ledger
 * (you decided, 1 Dec): it is refused without --reason, then logged with the flag "outside Sharet" (rail_outside_moves,
 * log warning, security log, "Funds moved between rails" on Payment rails). What each rail can pay out is RailFloat's.
 */
class LedgerFloat extends Command
{
    protected $signature = 'ledger:float {from : account code money leaves} {to : account code money arrives} {amount : what arrived, e.g. 5,000} {--charge=0 : what the sending rail charged on top} {--charge-account= : expense account for the charge (default by sender: 1160 → 5130, M-PESA → 5100)} {--note= : where it was done, the references} {--reason= : required when the move is between two rails (mixing funds)} {--by= : staff user id}';

    protected $description = 'Record a float move between two rail accounts, with the charge the move cost';

    /** Which expense a move's charge goes to, by the rail that sent it. */
    /** Which rail each rail account belongs to: a move between two of these mixes funds. */
    public const RAILS = ['1160' => 'Cloud9', '1110' => 'M-PESA paybill', '1120' => 'M-PESA paybill', '1150' => 'M-PESA paybill', '1130' => 'Cashia', '1140' => 'Gladys', '1210' => 'Bank', '1220' => 'Bank', '1250' => 'Bank', '1310' => 'Card'];

    public const CHARGE_ACCOUNTS = ['1160' => '5130', '1110' => '5100', '1120' => '5100', '1130' => '5130', '1140' => '5130', '1210' => '5110', '1220' => '5110'];

    public function handle(Ledger $ledger): int
    {
        $accounts = config('ledger.accounts');
        [$from, $to] = [(string) $this->argument('from'), (string) $this->argument('to')];
        foreach ([$from, $to] as $code) {
            if (($accounts[$code]['book'] ?? null) !== 'rail') {
                $this->error("$code is not a rail account (see config/ledger.php).");

                return self::FAILURE;
            }
        }
        if ($from === $to) {
            $this->error('From and to are the same account.');

            return self::FAILURE;
        }
        $cents = Money::cents($this->argument('amount'));
        $charge = Money::cents((string) ($this->option('charge') ?: '0'));
        $chargeAccount = (string) ($this->option('charge-account') ?: (self::CHARGE_ACCOUNTS[$from] ?? '5130'));
        if ($cents <= 0 || $charge < 0) {
            $this->error('The amount must be more than 0 and the charge 0 or more.');

            return self::FAILURE;
        }
        if ($charge > 0 && ($accounts[$chargeAccount]['type'] ?? null) !== 'expense') {
            $this->error("$chargeAccount is not an expense account.");

            return self::FAILURE;
        }

        $mixing = (self::RAILS[$from] ?? $from) !== (self::RAILS[$to] ?? $to);
        $reason = trim((string) $this->option('reason'));
        if ($mixing && mb_strlen($reason) < 10) {
            $this->error('Moving money from '.(self::RAILS[$from] ?? $from).' to '.(self::RAILS[$to] ?? $to).' mixes funds kept apart. Give the reason with --reason="…" (at least 10 characters).');

            return self::FAILURE;
        }

        if ($mixing) {
            $move = \App\Models\RailOutsideMove::create(['from_account' => $from, 'to_account' => $to, 'amount' => $cents, 'charge' => $charge,
                'reason' => mb_substr($reason, 0, 300), 'references' => $this->option('note') ? mb_substr((string) $this->option('note'), 0, 200) : null,
                'recorded_by' => $this->option('by'),
                'meta' => \App\Support\Provenance::capture(\App\Support\Provenance::cloud9() + ['note' => $this->option('note'), 'recorded_by_staff_id' => $this->option('by')])]);
            \App\Integrations\RailFloat::forget();
            \Illuminate\Support\Facades\Log::warning('Funds moved between rails outside Sharet', ['move' => $move->id, 'from' => $from, 'to' => $to, 'cents' => $cents, 'charge' => $charge, 'reason' => $reason]);
            \App\Security\Lockdown::log('funds moved between rails outside sharet', ['move' => $move->id, 'from' => $from, 'to' => $to, 'cents' => $cents, 'charge' => $charge]);
            $this->warn('Flagged "outside Sharet": '.(self::RAILS[$from] ?? $from).' → '.(self::RAILS[$to] ?? $to).', KES '.Money::format($cents)
                .($charge ? ' + charge '.Money::format($charge) : '').'. Logged, not in the ledger. Reason: '.$reason);

            return self::SUCCESS;
        }

        $memo = 'Float moved '.$from.' → '.$to.': KES '.Money::format($cents).' arrived'
            .($charge ? ', charge KES '.Money::format($charge).' ('.$chargeAccount.')' : '').($this->option('note') ? ' · '.$this->option('note') : '');
        try {
            $legs = [Ledger::debit($ledger->account($to), $cents)];
            if ($charge > 0) {
                $legs[] = Ledger::debit($ledger->account($chargeAccount), $charge);
            }
            $legs[] = Ledger::credit($ledger->account($from), $cents + $charge);
            $journal = $ledger->post('float:'.Str::uuid(), 'float_move', $legs, ['memo' => $memo, 'created_by' => $this->option('by')]);
        } catch (LedgerException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        \App\Security\Lockdown::log('ledger float move', ['from' => $from, 'to' => $to, 'cents' => $cents, 'charge' => $charge, 'charge_account' => $chargeAccount, 'journal' => $journal->id]);
        $this->info('Recorded: '.$memo.' (journal '.$journal->id.'). '.$from.' now KES '.Money::format($ledger->account($from)->fresh()->natural())
            .', '.$to.' KES '.Money::format($ledger->account($to)->fresh()->natural()).'.');

        return self::SUCCESS;
    }
}
