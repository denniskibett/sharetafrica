<?php

namespace App\Budgets;

use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\Budget;
use App\Models\RampOrder;
use App\Models\SavingsMove;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Schedules\Notices;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The Savings pot (v2.32): REAL, ring-fenced money. Each person has a ledger account 2120 "Customer savings"; moving
 * money in or out is one internal journal, Dr 2100 wallet / Cr 2120 savings (and back), with no rail and no fee. The pot
 * counts as money owed to the customer (config ledger.customer_liabilities), so reconciliation and the safeguarding
 * check still hold, and the wallet balance (2100) excludes it, so no payment can ever spend it.
 */
final class Savings
{
    public static function account(User $user): \App\Models\LedgerAccount
    {
        return app(Ledger::class)->account('2120', $user);
    }

    public static function balance(User $user): int
    {
        return self::account($user)->available();
    }

    /** Wallet to pot. $key makes a retry post once. */
    public static function add(User $user, int $cents, string $key, string $source = 'manual', ?RampOrder $order = null): SavingsMove
    {
        return self::move($user, $cents, "savings:in:{$key}", 'in', $source, $order);
    }

    /** Pot back to the wallet: free, any time. */
    public static function withdraw(User $user, int $cents, string $key): SavingsMove
    {
        return self::move($user, $cents, "savings:out:{$key}", 'out', 'manual', null);
    }

    private static function move(User $user, int $cents, string $key, string $dir, string $source, ?RampOrder $order): SavingsMove
    {
        if ($cents < 100 || $cents % 100 !== 0) {
            throw ValidationException::withMessages(['amount' => 'Use whole shillings, at least KES 1.']);
        }
        $ledger = app(Ledger::class);
        $wallet = $ledger->account('2100', $user);
        $pot = $ledger->account('2120', $user);
        [$from, $to] = $dir === 'in' ? [$wallet, $pot] : [$pot, $wallet];
        try {
            $journal = $ledger->post($key, $dir === 'in' ? 'savings_in' : 'savings_out',
                [Ledger::debit($from, $cents), Ledger::credit($to, $cents)], ['memo' => $dir === 'in' ? 'Wallet to savings' : 'Savings to wallet']);
        } catch (LedgerException $e) {
            throw $e->reason === 'insufficient_funds'
                ? ValidationException::withMessages(['amount' => $dir === 'in' ? 'Your wallet has KES '.Money::format(app(RampOrders::class)->walletBalance($user)).'.'
                    : 'Your savings pot has KES '.Money::format(self::balance($user)).'.']) : $e;
        }

        return SavingsMove::firstOrCreate(['journal_id' => $journal->id], ['user_id' => $user->id, 'direction' => $dir, 'amount' => $cents, 'source' => $source, 'order_id' => $order?->id]);
    }

    /** Round a wallet payment up to the next KES 10: the change goes into the pot. Quiet when off or the wallet has nothing to spare. */
    public static function roundUp(RampOrder $o): ?SavingsMove
    {
        $user = $o->user;
        if (! $user || $o->funding !== 'wallet' || $o->status !== 'paid') {
            return null;
        }
        $budget = Budget::where('user_id', $user->id)->where('kind', 'savings')->first();
        if (! $budget?->round_ups) {
            return null;
        }
        $change = (1000 - $o->total % 1000) % 1000;
        if ($change <= 0 || app(RampOrders::class)->walletBalance($user) < $change) {
            return null;
        }

        return self::add($user, $change, "roundup:{$o->uuid}", 'roundup', $o);
    }

    // ------------------------------------------------------------------ month, streak, reminders

    /** Net saved (in minus out) in a Nairobi month. */
    public static function savedIn(User $user, Carbon $month): int
    {
        [$from, $to] = Budgets::range($month);
        $rows = SavingsMove::where('user_id', $user->id)->whereBetween('created_at', [$from, $to])->get(['direction', 'amount']);

        return (int) ($rows->where('direction', 'in')->sum('amount') - $rows->where('direction', 'out')->sum('amount'));
    }

    /** Consecutive months the target was met, counting back from this one if it is already met, else from last month. */
    public static function streak(User $user, ?Budget $b = null): int
    {
        $b ??= Budget::where('user_id', $user->id)->where('kind', 'savings')->first();
        if (! $b || $b->amount <= 0) {
            return 0;
        }
        $m = now(\App\Schedules\Schedules::TZ)->startOfMonth();
        $n = 0;
        if (self::savedIn($user, $m) >= $b->amount) {
            $n = 1;
        }
        for ($i = 1; $i <= 36; $i++) {
            if (self::savedIn($user, $m->copy()->subMonthsNoOverflow($i)) < $b->amount) {
                break;
            }
            $n++;
        }

        return $n;
    }

    /** Savings reminders: at most one a day, never in quiet hours, none once this month's target is met, none when off. */
    public static function remindAll(?Carbon $now = null): int
    {
        $now ??= now();
        if (Notices::quiet($now)) {
            return 0;
        }
        $local = $now->copy()->setTimezone(\App\Schedules\Schedules::TZ);
        $n = 0;
        Budget::where('kind', 'savings')->where('rhythm', '!=', 'off')->where('amount', '>', 0)->get()->each(function (Budget $b) use ($local, $now, &$n) {
            $user = User::find($b->user_id);
            if (! $user || $user->trashed() || $user->is_business_wallet || $user->frozen_at) {
                return;
            }
            $last = $b->last_reminded_at?->copy()->setTimezone(\App\Schedules\Schedules::TZ);
            $due = match ($b->rhythm) {
                'weekly' => ! $last || $last->lte($local->copy()->subDays(7)),
                default => ! $last || $last->format('Y-m') !== $local->format('Y-m'),
            };
            if (! $due || ($last && $last->isSameDay($local))) {
                return;
            }
            $togo = $b->amount - self::savedIn($user, $local->copy()->startOfMonth());
            if ($togo <= 0) {
                return;   // the target is met
            }
            $b->forceFill(['last_reminded_at' => $now])->save();
            Notices::send($user, "savings-remind:{$user->id}:".$local->toDateString(), 'Time to top up your Savings', 'Top up your Savings',
                ['Time to top up your Savings: '.Notices::kes($togo).' to go this month to reach your '.Notices::kes($b->amount).' target.', 'Adding is free and takes a moment.'],
                ['label' => 'Add to Savings', 'url' => route('budgets.page')]);
            $n++;
        });

        return $n;
    }
}
