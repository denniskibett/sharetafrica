<?php

namespace App\Ramp;

use App\Fx\Rates;
use App\Models\RampOrder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sharet's rate is the standard (you decided, 2 Dec): customers pay Sharet's price whichever rail carries the money.
 * This checks every rail against it, so a rail that costs more than Sharet charges (a negative margin) is flagged to
 * negotiate with, never passed on: FX (Cloud9's dollar rate against Sharet's) and payments where Sharet kept less
 * than nothing. Daily (08:15) and on Revenue share.
 */
final class RailMargins
{
    /** @return array{at: string, fx: array, payments: array, flags: list<string>} */
    public static function check(): array
    {
        $flags = [];
        $fx = [];
        foreach (['USD'] as $cur) {
            try {
                $rates = app(Rates::class);
                $base = config('fx.base');
                config(['fx.base' => 'cbk']);   // Sharet's own price, whatever the setting
                $sharetBuy = $rates->kesPer($cur, 'buy');
                $sharetSell = $rates->kesPer($cur, 'sell');
                config(['fx.base' => $base]);
                $railBuy = Rates::cloud9KesPer($cur, 'buy');    // what Cloud9 charges Sharet for one unit
                $railSell = Rates::cloud9KesPer($cur, 'sell');  // what Cloud9 pays Sharet for one unit
                $row = ['currency' => $cur, 'rail' => 'Cloud9', 'sharet_buy' => $sharetBuy, 'rail_buy' => $railBuy, 'sharet_sell' => $sharetSell, 'rail_sell' => $railSell,
                    'margin_buy' => $railBuy !== null ? bcsub($sharetBuy, $railBuy, 4) : null, 'margin_sell' => $railSell !== null ? bcsub($railSell, $sharetSell, 4) : null];
                foreach (['buy' => 'Customers buying', 'sell' => 'Customers selling'] as $side => $who) {
                    if ($row['margin_'.$side] !== null && bccomp($row['margin_'.$side], '0', 4) < 0) {
                        $flags[] = "Cloud9's {$cur} rate costs Sharet KES ".ltrim($row['margin_'.$side], '-')." per {$cur} more than Sharet charges ({$who}: Sharet ".$row['sharet_'.$side].', Cloud9 '.$row['rail_'.$side].'). Talk to Cloud9.';
                    }
                }
                $fx[] = $row;
            } catch (\Throwable $e) {
                $fx[] = ['currency' => $cur, 'error' => mb_substr($e->getMessage(), 0, 120)];
            }
        }

        $negative = RampOrder::where('status', 'paid')->where('created_at', '>=', now()->subDays(30))->latest('id')->limit(2000)->get()
            ->map(fn ($o) => ['ref' => $o->sharetReference(), 'when' => $o->created_at->timezone('Africa/Nairobi')->format('j M, H:i')] + Revenue::split($o))
            ->filter(fn ($r) => $r['sharet'] < 0)->values();
        foreach ($negative->groupBy('rail') as $rail => $rows) {
            $flags[] = $rows->count().' '.\Illuminate\Support\Str::plural('payment', $rows->count())." on {$rail} in 30 days cost Sharet more than it charged (KES "
                .\App\Ledger\Money::format(-$rows->sum('sharet')).'). Talk to the rail.';
        }

        $result = ['at' => now()->toIso8601String(), 'fx' => $fx, 'payments' => $negative->take(20)->all(), 'flags' => $flags];
        Cache::put('rail-margins', $result, now()->addDay());
        $flags && Log::warning('A rail costs more than Sharet charges', ['flags' => $flags]);

        return $result;
    }
}
