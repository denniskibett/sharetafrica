<?php

namespace App\Console\Commands;

use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\LedgerJournal;
use App\Models\RampOrder;
use App\Ramp\MoneyIn;
use App\Support\Provenance;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * php artisan ledger:fund-to-wallet @dennis.kibet 6,005 --from-journal=26 --from-journal=30 --reason="…" --requested-by="Dennis Kibet"
 * Owner funds that were really one person's own money (e.g. sent from their own Cloud9 wallet) move into that person's
 * Sharet wallet: owner funds (3100) → their wallet (2100). Never more than the named owner-funding journals brought in,
 * and each journal only once. The journal carries everything: the journals it reclassifies, Cloud9's live balance and
 * wallet, the reason, who asked, who did it and from where. The person sees it in their activity.
 */
class LedgerFundToWallet extends Command
{
    protected $signature = 'ledger:fund-to-wallet {wallet : phone, Sharet ID or @name} {amount : e.g. 6,005}
        {--from-journal=* : the owner-funding journal(s) the money came in on} {--reason= : why it is theirs (10+ characters)}
        {--requested-by= : who asked for it} {--refs= : transfer references (Cloud9, M-PESA)} {--by= : staff user id}';

    protected $description = "Move owner funds into a person's Sharet wallet (it was their own money), with full metadata";

    public function handle(Ledger $ledger): int
    {
        $user = MoneyIn::match((string) $this->argument('wallet'));
        $cents = Money::cents((string) $this->argument('amount'));
        $reason = trim((string) $this->option('reason'));
        $ids = array_map('intval', (array) $this->option('from-journal'));
        if (! $user || $user->is_business_wallet) {
            $this->error('No personal Sharet account has that phone, Sharet ID or @name.');

            return self::FAILURE;
        }
        if ($cents <= 0 || mb_strlen($reason) < 10 || ! $ids || blank($this->option('requested-by'))) {
            $this->error('Give the amount, --from-journal (one or more), --reason (10+ characters) and --requested-by.');

            return self::FAILURE;
        }
        $journals = LedgerJournal::whereIn('id', $ids)->where('type', 'owner_funding')->get();
        if ($journals->count() !== count(array_unique($ids))) {
            $this->error('Each --from-journal must be an owner-funding journal.');

            return self::FAILURE;
        }
        $already = LedgerJournal::where('type', 'owner_funds_to_wallet')->get()->flatMap(fn ($j) => (array) ($j->meta['from_journals'] ?? []))->all();
        if (array_intersect($ids, $already)) {
            $this->error('Journal(s) '.implode(', ', array_intersect($ids, $already)).' were already moved to a wallet.');

            return self::FAILURE;
        }
        $brought = (int) \Illuminate\Support\Facades\DB::table('ledger_postings')->whereIn('journal_id', $ids)
            ->where('account_id', $ledger->account('3100')->id)->sum('amount');
        $brought = abs($brought);
        if ($cents > $brought) {
            $this->error('Those journals brought in KES '.Money::format($brought).': no more than that can move.');

            return self::FAILURE;
        }

        $meta = Provenance::capture(Provenance::cloud9() + [
            'from_journals' => $ids,
            'from_journals_detail' => $journals->map(fn ($j) => ['id' => $j->id, 'memo' => $j->memo, 'posted_at' => (string) $j->posted_at])->all(),
            'to_user_id' => $user->id, 'to_handle' => $user->handle, 'to_sharet_id' => $user->sharet_id, 'to_phone' => $user->phone,
            'amount_cents' => $cents, 'reason' => $reason, 'requested_by' => (string) $this->option('requested-by'),
            'references' => $this->option('refs') ?: null, 'recorded_by_staff_id' => $this->option('by') ?: null,
        ]);
        try {
            $order = RampOrder::create([
                'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'rail' => 'cloud9', 'destination_type' => 'wallet',
                'destination' => ['wallet' => 'Sharet wallet', 'via' => 'owner_funding', 'from' => 'Your Cloud9 wallet'], 'payer_phone' => (string) $user->phone, 'funding' => 'wallet',
                'amount' => $cents, 'fee' => 0, 'excise' => 0, 'rounding' => 0, 'total' => $cents, 'currency' => config('ledger.currency'),
                'status' => 'paid', 'quote_expires_at' => now(),
                'timeline' => [['at' => now()->toIso8601String(), 'text' => 'Added to your wallet: the money you sent to Sharet from your own wallet'.($this->option('refs') ? ' · '.$this->option('refs') : '')]],
            ]);
            $journal = $ledger->post('owner-to-wallet:'.implode('-', $ids).':'.$user->id, 'owner_funds_to_wallet', [
                Ledger::debit($ledger->account('3100'), $cents),
                Ledger::credit($ledger->account('2100', $user), $cents),
            ], ['source' => $order, 'memo' => "Owner funds to {$user->name}'s wallet · ".$reason, 'meta' => $meta, 'created_by' => $this->option('by')]);
        } catch (LedgerException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        \App\Security\Lockdown::log('owner funds to wallet', ['journal' => $journal->id, 'user' => $user->id, 'cents' => $cents, 'from' => $ids]);
        $this->info("Moved KES ".Money::format($cents)." of owner funds to {$user->name} (@{$user->handle}): journal {$journal->id}, order {$order->sharetReference()}. "
            .'Wallet now KES '.Money::format(app(\App\Ramp\RampOrders::class)->walletBalance($user)).'.');

        return self::SUCCESS;
    }
}
