<?php

namespace App\Integrations;

use App\Integrations\Cloud9\Cloud9Rail;
use App\Ledger\Ledger;
use App\Models\RailOutsideMove;
use Illuminate\Support\Facades\Cache;

/**
 * How much a rail can still pay out. Cloud9: its live available balance (money moved on its dashboard counts at once,
 * without touching Sharet's ledger). Other rails, which have no live balance to read: the books plus the moves logged
 * outside Sharet. Either way, less the payouts already in flight (the open holds on the rail's account).
 */
final class RailFloat
{
    public static function available(string $rail): int
    {
        $account = app(Ledger::class)->account(config("rails.accounts.{$rail}.payout"))->fresh();
        $base = $rail === 'cloud9' ? self::cloud9Live() : null;

        return ($base ?? self::booked($account->code)) - (int) $account->held;
    }

    /** The books plus what moved outside Sharet: what the rail should hold. */
    public static function booked(string $code): int
    {
        return app(Ledger::class)->account($code)->fresh()->natural() + RailOutsideMove::net($code);
    }

    /** Cloud9's live available balance in cents (15 s cache), or null when it can't be read (the books stand in). */
    public static function cloud9Live(): ?int
    {
        if (blank(\App\Services\Integrations::credentials('cloud9')['api_key'] ?? null)) {
            return null;
        }
        $cached = Cache::get('cloud9:live-available');
        if ($cached !== null) {
            return (int) $cached;
        }
        try {
            $rail = app(Cloud9Rail::class);
            $wallet = collect((array) $rail->http()->timeout(8)->get('wallets/')->json('results'))->firstWhere('wallet_id', $rail->mainWalletId());
            if (! $wallet || ! isset($wallet['available_balance'])) {
                return null;
            }
            $cents = (int) round(((float) $wallet['available_balance']) * 100);
            Cache::put('cloud9:live-available', $cents, now()->addSeconds(15));

            return $cents;
        } catch (\Throwable) {
            return null;
        }
    }

    /** After a payout or deposit, Cloud9's balance has moved: read it fresh next time. */
    public static function forget(): void
    {
        Cache::forget('cloud9:live-available');
    }
}
