<?php

namespace App\Budgets;

use App\Ledger\Money;
use App\Models\Budget;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Schedules\Notices;
use App\Schedules\Schedules;
use App\Support\Payees;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Budgets (v2.32): three spending budgets (Fun, Monthly, Business) and Savings. They only count and tell: a payment is
 * NEVER blocked for going over. Amber from 80%, red from 100%, and one message at each. Which payments count where:
 *   Monthly   every Personal payment (optionally only chosen categories)
 *   Business  every Business payment (optionally only chosen categories)
 *   Fun       Personal payments in its categories (default Food, Transport, Other)
 * A payment's tag and category are its own (set at payment, or re-tagged in Activity), else its saved payee's.
 */
final class Budgets
{
    public const KINDS = ['fun', 'monthly', 'business', 'savings'];

    public const NAMES = ['fun' => 'Fun', 'monthly' => 'Monthly', 'business' => 'Business', 'savings' => 'Savings'];

    public const FUN_CATEGORIES = ['Food', 'Transport', 'Other'];

    public const AMBER = 80;

    public static function range(Carbon $month): array
    {
        $start = $month->copy()->setTimezone(Schedules::TZ)->startOfMonth();

        return [$start->copy()->utc(), $start->copy()->addMonthNoOverflow()->startOfMonth()->utc()];
    }

    /** Seed suggested defaults the first time a person opens Budgets (what they spent last month shapes them). */
    public static function ensureDefaults(User $user): void
    {
        if (Budget::where('user_id', $user->id)->exists()) {
            return;
        }
        $last = now(Schedules::TZ)->subMonthNoOverflow()->startOfMonth();
        $rows = self::spending($user, $last);
        $spent = fn ($pick) => (int) $rows->filter($pick)->sum('amount');
        $round = fn (int $cents, int $step, int $min) => max($min, (int) (ceil($cents * 1.1 / 100 / $step) * $step) * 100);
        $default = [
            'fun' => $round($spent(fn ($r) => $r['tag'] === 'personal' && in_array($r['category'], self::FUN_CATEGORIES, true)), 1000, 500000),
            'monthly' => $round($spent(fn ($r) => $r['tag'] === 'personal'), 5000, 3000000),
            'business' => $round($spent(fn ($r) => $r['tag'] === 'business'), 5000, 5000000),
            'savings' => 200000,
        ];
        foreach (self::KINDS as $kind) {
            Budget::firstOrCreate(['user_id' => $user->id, 'kind' => $kind], [
                'name' => self::NAMES[$kind], 'amount' => $default[$kind], 'categories' => $kind === 'fun' ? self::FUN_CATEGORIES : null,
                'rhythm' => 'monthly', 'round_ups' => false,
            ]);
        }
    }

    /** A person's paid outgoing payments in a month, each as [tag, category, amount, total, id]. */
    public static function spending(User $user, Carbon $month)
    {
        [$from, $to] = self::range($month);
        $map = Payees::map($user);

        return RampOrder::where('user_id', $user->id)->where('status', 'paid')->whereIn('destination_type', Payees::TYPES)
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)->get()
            ->map(fn (RampOrder $o) => Payees::effective($o, $map) + ['amount' => (int) $o->amount, 'total' => (int) $o->total, 'id' => $o->id]);
    }

    public static function spent(Budget $b, $rows): int
    {
        return (int) $rows->filter(function ($r) use ($b) {
            $cats = array_filter((array) $b->categories);

            return match ($b->kind) {
                'business' => $r['tag'] === 'business' && (! $cats || in_array($r['category'], $cats, true)),
                'fun' => $r['tag'] === 'personal' && in_array($r['category'], $cats ?: self::FUN_CATEGORIES, true),
                'monthly' => $r['tag'] === 'personal' && (! $cats || in_array($r['category'], $cats, true)),
                default => false,
            };
        })->sum('amount');
    }

    public static function state(int $spent, int $limit): string
    {
        $pct = $limit > 0 ? $spent * 100 / $limit : ($spent > 0 ? 101 : 0);

        return $pct > 100 ? 'red' : ($pct >= 100 ? 'red' : ($pct >= self::AMBER ? 'amber' : 'ok'));
    }

    public static function presentOne(User $user, Budget $b, $rows, Carbon $month): array
    {
        $base = ['id' => $b->id, 'kind' => $b->kind, 'name' => $b->name, 'amount' => Money::format($b->amount), 'amount_cents' => $b->amount, 'categories' => $b->categories];
        if ($b->kind === 'savings') {
            $saved = Savings::savedIn($user, $month);
            $pct = $b->amount > 0 ? (int) min(100, round($saved * 100 / $b->amount)) : 0;

            return $base + ['target' => Money::format($b->amount), 'saved_this_month' => Money::format(max(0, $saved)), 'percent' => $pct, 'state' => 'ok',
                'pot' => Money::format(Savings::balance($user)), 'pot_cents' => Savings::balance($user), 'streak' => Savings::streak($user, $b),
                'round_ups' => $b->round_ups, 'rhythm' => $b->rhythm,
                'text' => 'KES '.Money::format(Savings::balance($user)).' in your pot · KES '.Money::format(max(0, $saved)).' of '.Money::format($b->amount).' saved this month'];
        }
        $spent = self::spent($b, $rows);
        $pct = $b->amount > 0 ? (int) round($spent * 100 / $b->amount) : 0;
        $state = self::state($spent, $b->amount);

        return $base + ['spent' => Money::format($spent), 'spent_cents' => $spent, 'percent' => $pct, 'state' => $state,
            'remaining' => Money::format(max(0, $b->amount - $spent)), 'over_by' => $spent > $b->amount ? Money::format($spent - $b->amount) : null,
            'text' => 'KES '.Money::format($spent).' of '.Money::format($b->amount).' spent'.($spent > $b->amount ? ' · KES '.Money::format($spent - $b->amount).' over' : ($state === 'amber' ? ' · nearly there' : ''))];
    }

    public static function overview(User $user, ?Carbon $month = null): array
    {
        self::ensureDefaults($user);
        $month ??= now(Schedules::TZ);
        $rows = self::spending($user, $month);
        $budgets = Budget::where('user_id', $user->id)->get()->sortBy(fn ($b) => array_search($b->kind, self::KINDS))->values();
        $end = $month->copy()->setTimezone(Schedules::TZ)->endOfMonth();

        return ['month' => $month->copy()->setTimezone(Schedules::TZ)->format('Y-m'), 'month_label' => $month->copy()->setTimezone(Schedules::TZ)->format('F'),
            'days_left' => max(0, (int) now(Schedules::TZ)->startOfDay()->diffInDays($end->startOfDay(), false)),
            'budgets' => $budgets->map(fn ($b) => self::presentOne($user, $b, $rows, $month))->all(),
            'note' => 'Budgets are for your own tracking. Sharet does not block payments when you go over.'];
    }

    /** Home: rings, the pot under the balance, the next bill. */
    public static function summary(User $user): array
    {
        $o = self::overview($user);
        $balance = app(RampOrders::class)->walletBalance($user);
        $pot = Savings::balance($user);
        $next = Schedules::next($user);

        return ['available' => Money::format($balance), 'available_cents' => $balance,
            'savings' => $pot > 0 ? Money::format($pot) : null, 'savings_cents' => $pot, 'savings_line' => $pot > 0 ? '+ KES '.number_format($pot / 100, $pot % 100 ? 2 : 0).' in Savings' : null,
            'month_label' => $o['month_label'], 'days_left' => $o['days_left'],
            'rings' => array_map(fn ($b) => ['kind' => $b['kind'], 'name' => $b['name'], 'percent' => $b['percent'], 'state' => $b['state'],
                'set' => $b['amount_cents'] > 0,
                'line' => $b['amount_cents'] <= 0 ? 'Set' : ($b['kind'] === 'savings' ? 'KES '.self::short($b['saved_this_month']).' saved'
                    : ($b['over_by'] ? 'KES '.self::short($b['over_by']).' over' : 'KES '.self::short($b['remaining']).' left'))], $o['budgets']),
            'next_scheduled' => $next ? ['id' => $next['id'], 'payee' => $next['payee'], 'amount' => $next['amount'], 'date' => $next['next_date'], 'days_until' => $next['days_until'],
                'mode' => $next['mode'], 'text' => $next['payee'].' '.($next['days_until'] === 0 ? 'today' : ($next['days_until'] === 1 ? 'tomorrow' : 'in '.$next['days_until'].' days'))] : null];
    }

    /** "12,500.00" → "12,500"; keeps cents only when there are some. */
    private static function short(string $formatted): string
    {
        return str_ends_with($formatted, '.00') ? substr($formatted, 0, -3) : $formatted;
    }

    public static function update(User $user, string $kind, array $in): Budget
    {
        self::ensureDefaults($user);
        $b = Budget::where('user_id', $user->id)->where('kind', $kind)->firstOrFail();
        if (isset($in['amount'])) {
            $c = (int) round((float) str_replace(',', '', (string) $in['amount']) * 100);
            if ($c < 0 || $c % 100 !== 0) {
                throw ValidationException::withMessages(['amount' => 'Use whole shillings.']);
            }
            $b->amount = $c;
        }
        isset($in['name']) && $b->name = trim($in['name']);
        if (array_key_exists('categories', $in) && $kind !== 'savings') {
            $b->categories = array_values(array_intersect((array) $in['categories'], Payees::CATEGORIES)) ?: null;
        }
        if ($kind === 'savings') {
            isset($in['rhythm']) && $b->rhythm = $in['rhythm'];
            array_key_exists('round_ups', $in) && $b->round_ups = (bool) $in['round_ups'];
        }
        $b->save();

        return $b;
    }

    // ------------------------------------------------------------------ after a payment

    /** A payment has gone through: round it up into Savings if asked, and tell the person at 80% and 100% (once each a month). Never throws. */
    public static function afterPaid(RampOrder $o): void
    {
        try {
            $user = $o->user;
            if (! $user || $user->is_business_wallet || ! in_array($o->destination_type, Payees::TYPES, true)) {
                return;
            }
            Savings::roundUp($o);
            self::alerts($user);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function alerts(User $user): int
    {
        if (! Budget::where('user_id', $user->id)->exists()) {
            return 0;   // no budgets set up yet: nothing to measure
        }
        $month = now(Schedules::TZ);
        $key = $month->format('Y-m');
        $rows = self::spending($user, $month);
        $sent = 0;
        foreach (Budget::where('user_id', $user->id)->where('kind', '!=', 'savings')->where('amount', '>', 0)->get() as $b) {
            $spent = self::spent($b, $rows);
            $done = (array) (($b->notified ?? [])[$key] ?? []);
            foreach ([100 => $spent >= $b->amount, self::AMBER => $spent * 100 >= $b->amount * self::AMBER] as $pct => $hit) {
                if (! $hit || in_array($pct, $done, true)) {
                    continue;
                }
                $done[] = $pct;
                $pct === 100 && ! in_array(self::AMBER, $done, true) && $done[] = self::AMBER;   // jumped past 80: one message
                $b->forceFill(['notified' => [$key => array_values(array_unique($done))]])->save();
                Notices::send($user, "budget:{$b->id}:{$key}:{$pct}", "{$b->name} budget", $pct === 100 ? "{$b->name} budget: you are over" : "{$b->name} budget: 80% used",
                    [$pct === 100 ? "You have used all of your {$b->name} budget: ".Notices::kes($spent).' of '.Notices::kes($b->amount).'.' : "You have used 80% of your {$b->name} budget: ".Notices::kes($spent).' of '.Notices::kes($b->amount).'.',
                        'Sharet does not block payments: this is only to help you keep track.'], ['label' => 'See budgets', 'url' => route('budgets.page')]);
                $sent++;

                break;   // the highest one reached; the other is covered
            }
        }

        return $sent;
    }

    // ------------------------------------------------------------------ month-end recap

    public static function recap(User $user, ?Carbon $month = null): array
    {
        self::ensureDefaults($user);
        $month ??= now(Schedules::TZ)->subMonthNoOverflow();
        $month = $month->copy()->setTimezone(Schedules::TZ)->startOfMonth();
        $rows = self::spending($user, $month);
        $prev = self::spending($user, $month->copy()->subMonthNoOverflow());
        $total = (int) $rows->sum('amount');
        $before = (int) $prev->sum('amount');
        $top = $rows->groupBy(fn ($r) => $r['category'] ?: 'Other')->map(fn ($g, $c) => ['category' => $c, 'amount' => Money::format((int) $g->sum('amount')), 'cents' => (int) $g->sum('amount')])
            ->sortByDesc('cents')->take(4)->values();
        $budgets = Budget::where('user_id', $user->id)->get();
        $track = $budgets->filter(fn ($b) => $b->kind === 'savings' ? Savings::savedIn($user, $month) >= $b->amount : self::spent($b, $rows) <= $b->amount)->count();
        $saved = Savings::savedIn($user, $month);

        return ['month' => $month->format('Y-m'), 'month_label' => $month->format('F'), 'spent' => Money::format($total), 'spent_cents' => $total, 'payments' => $rows->count(),
            'vs_last_month' => ['cents' => $total - $before, 'text' => $before === 0 ? null : 'KES '.Money::format(abs($total - $before)).($total <= $before ? ' less' : ' more').' than '.$month->copy()->subMonthNoOverflow()->format('F')],
            'top_categories' => $top, 'budgets_on_track' => $track, 'budgets_total' => $budgets->count(),
            'saved' => Money::format(max(0, $saved)), 'saved_cents' => max(0, $saved), 'streak' => Savings::streak($user)];
    }
}
