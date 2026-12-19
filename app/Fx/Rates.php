<?php

namespace App\Fx;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fiat-only FX on the day's reference rate (CBK for KES/USD, else Safaricom's) plus Sharet's buy markup or less its
 * sell markdown (config/fx.php).
 *
 *   record('KES/UGX', '28.65')            treasury, each morning
 *   quote('KES', 'UGX', 1_000_000)        KES 10,000.00 → UGX the customer gets, locked 15 min
 *
 * Amounts are integer minor units (cents). Rates are decimal strings worked with bcmath, never floats.
 * The customer rate is always worse than the reference by the margin, and payouts round DOWN, so every
 * conversion favours Sharet; the difference is reported as `spread` for booking to FX income.
 */
class Rates
{
    public const SCALE = 8;

    public function record(string $pair, string $rate, ?string $date = null, ?int $by = null, bool $confirm = false, ?string $note = null, ?string $source = null): object
    {
        [$base, $quote] = $this->pair($pair);
        if (! is_numeric($rate) || bccomp($rate, '0', self::SCALE) <= 0) {
            throw FxException::make('invalid_rate', 'A rate must be a positive number.');
        }
        $date ??= now(config('fx.timezone'))->toDateString();
        $previous = DB::table('fx_rates')->where('pair', "$base/$quote")->where('rate_date', '<', $date)->orderByDesc('rate_date')->orderByDesc('id')->value('rate');
        if ($previous && ! $confirm) {
            $move = abs((float) bcdiv(bcsub($rate, (string) $previous, self::SCALE), (string) $previous, self::SCALE)) * 100;
            if ($move > config('fx.max_daily_move_pct')) {
                throw FxException::make('rate_jump', sprintf('%s moved %.1f%% from yesterday (%s). Check the Safaricom rate and confirm.', "$base/$quote", $move, $previous));
            }
        }
        $id = DB::table('fx_rates')->insertGetId(['pair' => "$base/$quote", 'rate' => $rate, 'rate_date' => $date, 'source' => $source ?? config('fx.source'),
            'recorded_by' => $by, 'note' => $note, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('fx_rates')->find($id);
    }

    /** Today's reference rate for BASE/QUOTE (latest correction wins). Throws if today's is missing. */
    public function reference(string $pair): string
    {
        [$base, $quote] = $this->pair($pair);
        $today = now(config('fx.timezone'))->toDateString();
        $rate = DB::table('fx_rates')->where('pair', "$base/$quote")->where('rate_date', $today)->orderByDesc('id')->value('rate');
        if (! $rate && ($mid = self::cloud9Mid($base, $quote)) !== null) {
            $rate = $mid;   // Cloud9 is the rate source (19 Dec): its live mid-rate when today's isn't recorded (CBK blocks bots)
        }
        if (! $rate) {
            throw FxException::make('rate_stale', "No Safaricom rate recorded for $base/$quote today. Cross-currency payments are paused until treasury records it.");
        }

        return bcadd((string) $rate, '0', self::SCALE); // same 8-place string on every database
    }

    /**
     * What the customer gets for $amount (minor units of $from), locked 15 minutes. KES→foreign is a buy: the customer
     * pays the reference rate plus the buy markup. Foreign→KES is a sell: they get the reference less the sell markdown.
     */
    public function quote(string $from, string $to, int $amount): array
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        $this->fiat($from);
        $this->fiat($to);
        if ($amount <= 0) {
            throw FxException::make('invalid_amount', 'The amount must be more than zero.');
        }
        [$pair, $direct] = $this->find($from, $to);
        $ref = $this->reference($pair);
        $side = $direct ? 'buy' : 'sell';   // pairs are KES/X: from KES = buying X
        $foreign = $direct ? $to : $from;
        $fixed = $this->fixedKes($foreign, $side);
        $bps = $fixed === null ? $this->markupBps($side) : null;

        // Units of $to per 1 $from: the reference, then the markup in Sharet's favour
        $refRate = $direct ? $ref : bcdiv('1', $ref, self::SCALE);
        if ($fixed !== null) {
            // a fixed number of shillings per unit: what one unit costs (buy) or fetches (sell) in KES
            $kesPerUnit = $this->kesPer($foreign, $side, bcdiv('1', $ref, self::SCALE), self::SCALE);
            $customerRate = $side === 'buy' ? bcdiv('1', $kesPerUnit, self::SCALE) : $kesPerUnit;
        } else {
            $m = bcdiv((string) $bps, '10000', self::SCALE);
            $customerRate = $side === 'buy'
                ? bcdiv($refRate, bcadd('1', $m, self::SCALE), self::SCALE)    // X costs (1 + markup) × the reference in KES
                : bcmul($refRate, bcsub('1', $m, self::SCALE), self::SCALE);   // X fetches (1 − markdown) × the reference in KES
        }

        $toAmount = (int) bcmul((string) $amount, $customerRate, 0);            // bcmul with scale 0 truncates: rounds down
        $atReference = (int) bcmul((string) $amount, $refRate, 0);

        return [
            'from' => $from, 'to' => $to, 'amount' => $amount, 'to_amount' => $toAmount, 'side' => $side,
            'reference_rate' => $refRate, 'customer_rate' => $customerRate, 'markup_bps' => $bps, 'markup_kes' => $fixed,
            'spread' => $atReference - $toAmount,                                // in $to minor units, Sharet's
            'source' => DB::table('fx_rates')->where('pair', $pair)->where('rate_date', now(config('fx.timezone'))->toDateString())->orderByDesc('id')->value('source') ?? config('fx.source'),
            'pair' => $pair,
            'expires_at' => now()->addMinutes(config('fx.quote_minutes'))->toIso8601String(),
        ];
    }

    /** Sharet's markup in basis points: 'buy' (customer buys foreign currency) or 'sell' (customer sells it). */
    public function markupBps(string $side): int
    {
        return (int) ($side === 'buy' ? config('fx.buy_markup_bps') : config('fx.sell_markdown_bps'));
    }

    /** Sharet's fixed markup in KES per unit for $currency ('buy' or 'sell'), or null when it is priced in basis points. */
    public function fixedKes(string $currency, string $side): ?string
    {
        $v = config('fx.fixed_kes.'.strtoupper($currency).'.'.$side);

        return is_numeric($v) ? bcadd((string) $v, '0', 2) : null;
    }

    /** What a customer pays in KES for one unit of $currency today ('buy') or gets for it ('sell'). */
    public function kesPer(string $currency, string $side = 'buy', ?string $kesPerReference = null, int $scale = 4): string
    {
        if (config('fx.base') === 'cloud9' && ($cost = self::cloud9KesPer(strtoupper($currency), $side)) !== null) {
            // What Cloud9 charges (buy) or pays (sell) per unit, then Sharet's margin in its favour: a fixed number of
            // shillings where set (USD: +1.30 buying, −2.00 selling), else cloud9_margin_bps
            if (($fixed = config('fx.cloud9_fixed_kes.'.strtoupper($currency).'.'.$side)) !== null) {
                $v = $side === 'buy' ? bcadd($cost, (string) $fixed, self::SCALE) : bcsub($cost, (string) $fixed, self::SCALE);
            } else {
                $m = bcdiv((string) config('fx.cloud9_margin_bps'), '10000', self::SCALE);
                $v = $side === 'buy' ? bcmul($cost, bcadd('1', $m, self::SCALE), self::SCALE) : bcmul($cost, bcsub('1', $m, self::SCALE), self::SCALE);
            }

            return bcadd($v, '0', $scale);
        }
        $kesPerReference ??= bcdiv('1', $this->reference('KES/'.strtoupper($currency)), self::SCALE);
        if (($fixed = $this->fixedKes($currency, $side)) !== null) {
            $v = $side === 'buy' ? bcadd($kesPerReference, $fixed, self::SCALE) : bcsub($kesPerReference, $fixed, self::SCALE);
        } else {
            $m = bcdiv((string) $this->markupBps($side), '10000', self::SCALE);
            $v = $side === 'buy' ? bcmul($kesPerReference, bcadd('1', $m, self::SCALE), self::SCALE) : bcmul($kesPerReference, bcsub('1', $m, self::SCALE), self::SCALE);
        }

        return bcadd($v, '0', $scale);
    }

    /**
     * With FX_BASE=cloud9: the pair at the middle of Cloud9's buy and sell price, as stored (units of $quote per $base,
     * e.g. KES/USD = dollars per shilling); null when the base isn't Cloud9 or it can't be read.
     */
    public static function cloud9Mid(string $base, string $quote): ?string
    {
        if (config('fx.base') !== 'cloud9' || $base !== 'KES') {
            return null;
        }
        $buy = self::cloud9KesPer($quote, 'buy');
        $sell = self::cloud9KesPer($quote, 'sell');
        if ($buy === null || $sell === null) {
            return null;
        }
        $kesPerUnit = bcdiv(bcadd($buy, $sell, self::SCALE), '2', self::SCALE);

        return bcdiv('1', $kesPerUnit, self::SCALE);
    }

    /**
     * Shillings per unit at Cloud9's live indicative rate: what Cloud9 charges for one unit when the customer buys it
     * (KES→X), or pays for one when they sell (X→KES). 10-minute cache; its last rate (up to a day) when it can't be read.
     */
    public static function cloud9KesPer(string $currency, string $side): ?string
    {
        if (blank(\App\Services\Integrations::credentials('cloud9')['api_key'] ?? null)) {
            return null;
        }
        $key = "fx:cloud9:{$currency}:{$side}";
        $fresh = \Illuminate\Support\Facades\Cache::get($key);
        if ($fresh !== null) {
            return $fresh;
        }
        try {
            [$from, $to] = $side === 'buy' ? ['KES', $currency] : [$currency, 'KES'];
            $rate = (string) app(\App\Integrations\Cloud9\Cloud9Rail::class)->http()->timeout(8)->get('fx/rates/', ['from' => $from, 'to' => $to])->throw()->json('rate');
            if (! is_numeric($rate) || bccomp($rate, '0', 8) <= 0) {
                throw new \RuntimeException('no rate');
            }
            $kesPer = $side === 'buy' ? bcdiv('1', $rate, self::SCALE) : bcadd($rate, '0', self::SCALE);   // KES→X comes as X per KES
            \Illuminate\Support\Facades\Cache::put($key, $kesPer, now()->addMinutes(10));
            \Illuminate\Support\Facades\Cache::put($key.':last', $kesPer, now()->addDay());

            return $kesPer;
        } catch (\Throwable) {
            return \Illuminate\Support\Facades\Cache::get($key.':last');
        }
    }

    protected function find(string $from, string $to): array
    {
        foreach (config('fx.pairs') as $pair) {
            [$b, $q] = explode('/', $pair);
            if ($b === $from && $q === $to) {
                return [$pair, true];
            }
            if ($b === $to && $q === $from) {
                return [$pair, false];
            }
        }
        throw FxException::make('pair_not_offered', "Sharet doesn't convert $from to $to.");
    }

    protected function pair(string $pair): array
    {
        $parts = explode('/', strtoupper(trim($pair)));
        if (count($parts) !== 2) {
            throw FxException::make('invalid_pair', 'Write a pair as BASE/QUOTE, e.g. KES/UGX.');
        }
        array_map([$this, 'fiat'], $parts);
        if (! in_array(implode('/', $parts), config('fx.pairs'), true)) {
            throw FxException::make('pair_not_offered', implode('/', $parts).' is not an offered pair.');
        }

        return $parts;
    }

    /** Strictly fiat: ISO 4217 currencies from config only. Anything else (virtual assets included) is refused. */
    public function fiat(string $code): void
    {
        if (! in_array(strtoupper($code), config('fx.currencies'), true)) {
            throw FxException::make('not_fiat', "$code is not a supported fiat currency. Sharet handles fiat money only.");
        }
    }
}
