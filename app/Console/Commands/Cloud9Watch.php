<?php

namespace App\Console\Commands;

use App\Integrations\Cloud9\Cloud9Rail;
use App\Ledger\Ledger;
use App\Ledger\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the Cloud9 wallet honest between nightly reconciliations (every 10 minutes, V2ServiceProvider):
 *  - Cloud9's own balance against the books (ledger 1160). Cloud9 takes a payout off its balance when it succeeds,
 *    exactly when 1160 is debited, so the two should agree; a gap seen on two runs in a row (not a payment caught
 *    between Cloud9 and its webhook) is a critical alert.
 *  - Float: what 1160 can still pay out (balance less payouts in flight). Below rails.cloud9_low_float payouts start
 *    being refused with "float is low": fund Cloud9, then record it (ledger:fund 1160 <amount>).
 * The last result is shown on System › Payment rails.
 */
class Cloud9Watch extends Command
{
    protected $signature = 'cloud9:watch';

    protected $description = 'Compare the Cloud9 wallet with the books and warn on a gap or low float';

    public const CACHE = 'cloud9:watch';

    public function handle(Ledger $ledger, Cloud9Rail $rail): int
    {
        try {
            $walletId = $rail->mainWalletId();
            $wallet = collect((array) $rail->http()->get('wallets/')->throw()->json('results'))->firstWhere('wallet_id', $walletId)
                ?? throw new \RuntimeException("Cloud9 wallet $walletId not found.");
        } catch (\Throwable $e) {
            Log::warning('cloud9:watch could not read Cloud9', ['error' => $e->getMessage()]);
            Cache::put(self::CACHE, ['at' => now()->toIso8601String(), 'ok' => false, 'error' => $e->getMessage()], now()->addDay());
            $this->error('Could not read Cloud9: '.$e->getMessage());

            return self::FAILURE;
        }

        $account = $ledger->account('1160')->fresh();
        $books = \App\Integrations\RailFloat::booked('1160');   // the books plus money moved between rails outside Sharet
        $inFlight = (int) $account->held;
        $cloud9 = Money::cents((string) $wallet['current_balance']);
        $available = Money::cents((string) ($wallet['available_balance'] ?? $wallet['current_balance']));
        $gap = $cloud9 - $books;
        $tolerance = (int) config('rails.cloud9_gap_tolerance', 100);   // cents: rounding on charges
        $low = (int) config('rails.cloud9_low_float', 500_000);
        $canPay = $books - $inFlight;

        $previous = Cache::get(self::CACHE);
        $gapAgain = abs($gap) > $tolerance && abs((int) ($previous['gap'] ?? 0)) > $tolerance;
        $status = [
            'at' => now()->toIso8601String(), 'ok' => ! $gapAgain && $canPay >= $low,
            'environment' => $rail->credentials()['environment'] ?? 'sandbox',
            'cloud9' => $cloud9, 'cloud9_available' => $available, 'books' => $books, 'in_flight' => $inFlight,
            'can_pay' => $canPay, 'gap' => $gap, 'gap_confirmed' => $gapAgain, 'low' => $canPay < $low, 'low_threshold' => $low, 'wallet_id' => $walletId,
        ];
        Cache::put(self::CACHE, $status, now()->addDay());

        $this->line('Cloud9 holds KES '.Money::format($cloud9).' (available '.Money::format($available).'); the books (1160) say KES '.Money::format($books)
            .', KES '.Money::format($inFlight).' in flight, KES '.Money::format($canPay).' free to pay out.');
        if ($gapAgain) {
            Log::critical('Cloud9 balance and the books disagree', $status);
            $this->error('Gap of KES '.Money::format($gap).' on two runs in a row: '.($gap > 0
                ? 'Cloud9 has more than the books (money in not booked yet: a paybill deposit to an unknown account, or funding not recorded with ledger:fund).'
                : 'the books have more than Cloud9 (a payout or charge Cloud9 took that Sharet has not booked). Pause payouts until explained.'));
        } elseif (abs($gap) > $tolerance) {
            $this->warn('Gap of KES '.Money::format($gap).': checking again next run before alerting (a payment may be between Cloud9 and its webhook).');
        }
        if ($canPay < $low) {
            Log::warning('Cloud9 float is low', $status);
            $this->warn('Float is low: KES '.Money::format($canPay).' free (alert below KES '.Money::format($low).'). Fund Cloud9, then: php artisan ledger:fund 1160 <amount>');
        }

        return $gapAgain ? self::FAILURE : self::SUCCESS;
    }
}
