<?php

namespace App\Schedules;

use App\Ledger\Money;
use App\Models\Payee;
use App\Models\RampOrder;
use App\Models\ScheduledPayment;
use App\Models\ScheduledPaymentRun;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Support\Freeze;
use App\Support\Payees;
use App\Support\TransactionPin;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Scheduled payments (v2.32). Two modes: auto_pay (one PIN at setup; on the day Sharet pays from the wallet through the
 * normal RampOrders pipeline, so limits, AML, fees and freeze all apply) and remind_me (a message with a link; the
 * person pays with their PIN). Dates are Africa/Nairobi; a payment is due at 08:00 that day.
 *
 * A run is one (schedule, date) row with a UNIQUE key, so the job running twice, or a retry, can never pay a date twice.
 * Short balance: nothing is partly paid; tries again at 18:00 and the next morning at 08:00, then the run is missed.
 */
final class Schedules
{
    public const TZ = 'Africa/Nairobi';

    public const FREQUENCIES = ['once', 'weekly', 'every_n_weeks', 'monthly_day', 'last_day_of_month'];

    public const DUE_HOUR = 8;

    public const RETRY_HOUR = 18;

    public const MAX_ATTEMPTS = 3;

    // ------------------------------------------------------------------ dates

    /** The occurrence number $n (from 0) of this schedule, a Nairobi date, or null for a "once" past its first. */
    public static function occurrence(ScheduledPayment $s, int $n): ?Carbon
    {
        $start = Carbon::parse($s->start_date->toDateString(), self::TZ)->startOfDay();

        return match ($s->frequency) {
            'once' => $n === 0 ? $start : null,
            'weekly' => $start->copy()->addWeeks($n),
            'every_n_weeks' => $start->copy()->addWeeks($n * max(1, (int) $s->interval)),
            'monthly_day' => self::monthDay($start->copy()->startOfMonth()->addMonthsNoOverflow($n), (int) $s->day ?: $start->day),
            'last_day_of_month' => $start->copy()->startOfMonth()->addMonthsNoOverflow($n)->endOfMonth()->startOfDay(),
            default => null,
        };
    }

    /** Day 31 (or any day the month lacks) means the last day of that month. */
    private static function monthDay(Carbon $month, int $day): Carbon
    {
        return $month->copy()->startOfMonth()->addDays(min($day, $month->daysInMonth) - 1)->startOfDay();
    }

    /** First date on or after $from (a Nairobi date) that is not before the start; null when the schedule has ended by then. */
    public static function dateOnOrAfter(ScheduledPayment $s, Carbon $from): ?Carbon
    {
        $from = $from->copy()->setTimezone(self::TZ)->startOfDay();
        for ($n = 0; $n < 1200; $n++) {
            $d = self::occurrence($s, $n);
            if (! $d) {
                return null;
            }
            if ($d->gte($from) && $d->gte(Carbon::parse($s->start_date->toDateString(), self::TZ))) {
                return self::within($s, $d);
            }
        }

        return null;
    }

    /** The end rules: after N payments, or on a date. */
    private static function within(ScheduledPayment $s, Carbon $d): ?Carbon
    {
        if ($s->end_mode === 'on_date' && $s->end_date && $d->gt(Carbon::parse($s->end_date->toDateString(), self::TZ))) {
            return null;
        }
        if ($s->end_mode === 'after_n' && $s->exists && $s->runs()->count() >= (int) $s->end_after) {
            return null;
        }

        return $d;
    }

    public static function dueAt(Carbon $date): Carbon
    {
        return $date->copy()->setTimezone(self::TZ)->setTime(self::DUE_HOUR, 0)->utc();
    }

    /** Point the schedule at its next date (from $from), or end it. */
    public static function advance(ScheduledPayment $s, ?Carbon $from = null): ScheduledPayment
    {
        $next = self::dateOnOrAfter($s, $from ?? now(self::TZ));
        $s->forceFill($next ? ['next_run_at' => self::dueAt($next)] : ['next_run_at' => null, 'status' => 'ended'])->save();

        return $s;
    }

    public static function nextDate(ScheduledPayment $s): ?Carbon
    {
        return $s->next_run_at?->copy()->setTimezone(self::TZ)->startOfDay();
    }

    // ------------------------------------------------------------------ create and change

    public static function create(User $user, array $in): ScheduledPayment
    {
        $payee = Payee::where('user_id', $user->id)->findOrFail($in['payee_id']);
        $s = new ScheduledPayment([
            'user_id' => $user->id, 'payee_id' => $payee->id, 'payee_name' => $payee->name, 'dest_type' => $payee->type, 'destination' => $payee->destination,
            'amount' => self::cents($in['amount']), 'tag' => $in['tag'] ?? $payee->tag ?? 'personal', 'category' => array_key_exists('category', $in) ? ($in['category'] ?: null) : $payee->category,
            'status' => 'active',
        ]);
        if (array_key_exists('for', $in)) {
            $f = Payees::resolveFor($user, $in['for']);
            $s->tag = $f['tag'];
            $s->for_company_id = $f['for_company_id'];
        } elseif ($s->tag === 'business') {
            $s->for_company_id = $payee->for_company_id;
        }
        self::fill($s, $in);
        self::approve($user, $s, $in);
        self::assertStartIsFuture($s);
        $s->save();

        return self::advance($s, Carbon::parse($s->start_date->toDateString(), self::TZ));
    }

    public static function update(User $user, ScheduledPayment $s, array $in): ScheduledPayment
    {
        $before = [$s->amount, $s->mode, $s->payee_id];
        if (isset($in['payee_id']) && (int) $in['payee_id'] !== $s->payee_id) {
            $p = Payee::where('user_id', $user->id)->findOrFail($in['payee_id']);
            $s->fill(['payee_id' => $p->id, 'payee_name' => $p->name, 'dest_type' => $p->type, 'destination' => $p->destination]);
        }
        isset($in['amount']) && $s->amount = self::cents($in['amount']);
        isset($in['tag']) && $s->tag = $in['tag'];
        if (array_key_exists('for', $in)) {
            $f = Payees::resolveFor($user, $in['for']);
            $s->tag = $f['tag'];
            $s->for_company_id = $f['for_company_id'];
        }
        array_key_exists('category', $in) && $s->category = $in['category'] ?: null;
        $timing = array_intersect_key($in, array_flip(['frequency', 'interval', 'day', 'start_date', 'end_mode', 'end_after', 'end_date', 'mode']));
        $timing && self::fill($s, $timing + $s->only(['frequency', 'interval', 'day', 'end_mode', 'end_after', 'end_date', 'mode']) + ['start_date' => $s->start_date->toDateString()]);
        // changing who or how much an auto-pay takes needs the PIN again
        if ($s->mode === 'auto_pay' && $before !== [$s->amount, $s->mode, $s->payee_id]) {
            self::approve($user, $s, $in);
        }
        $s->save();
        if ($s->status === 'active') {
            self::advance($s, max(now(self::TZ), Carbon::parse($s->start_date->toDateString(), self::TZ)));
        }

        return $s->fresh();
    }

    private static function fill(ScheduledPayment $s, array $in): void
    {
        $freq = $in['frequency'] ?? null;
        if (! in_array($freq, self::FREQUENCIES, true)) {
            throw ValidationException::withMessages(['frequency' => 'Choose how often.']);
        }
        $mode = $in['mode'] ?? null;
        if (! in_array($mode, ['auto_pay', 'remind_me'], true)) {
            throw ValidationException::withMessages(['mode' => 'Choose Auto-pay or Remind me.']);
        }
        $end = $in['end_mode'] ?? 'never';
        $s->fill([
            'frequency' => $freq, 'mode' => $mode, 'interval' => $freq === 'every_n_weeks' ? max(2, min(12, (int) ($in['interval'] ?? 2))) : 1,
            'day' => $freq === 'monthly_day' ? max(1, min(31, (int) ($in['day'] ?? Carbon::parse($in['start_date'])->day))) : null,
            'start_date' => Carbon::parse($in['start_date'], self::TZ)->toDateString(),
            'end_mode' => $freq === 'once' ? 'never' : $end,
            'end_after' => $end === 'after_n' ? max(1, (int) ($in['end_after'] ?? 1)) : null,
            'end_date' => $end === 'on_date' ? Carbon::parse($in['end_date'], self::TZ)->toDateString() : null,
        ]);
    }

    private static function assertStartIsFuture(ScheduledPayment $s): void
    {
        if (Carbon::parse($s->start_date->toDateString(), self::TZ)->lt(now(self::TZ)->startOfDay())) {
            throw ValidationException::withMessages(['start_date' => 'Pick today or a later date for the first payment.']);
        }
    }

    /** Auto-pay is approved once, with the PIN or the phone's own lock within its limit (v2.33). Only that it happened, and when, is kept. */
    private static function approve(User $user, ScheduledPayment $s, array $in): void
    {
        if ($s->mode !== 'auto_pay') {
            return;
        }
        // the app passes 'approver': checks the phone's fingerprint/lock or quick-pay limit (QuickPay::approve), else the PIN
        isset($in['approver']) ? ($in['approver'])($s->amount) : TransactionPin::check($user, $in['pin'] ?? null);
        $s->pin_approved_at = now();
    }

    private static function cents(mixed $amount): int
    {
        $c = (int) round(((float) str_replace(',', '', (string) $amount)) * 100);
        if ($c < config('pricing.min_amount') || $c % 100 !== 0) {
            throw ValidationException::withMessages(['amount' => 'Use whole shillings, at least KES '.Money::format(config('pricing.min_amount')).'.']);
        }

        return $c;
    }

    public static function pause(ScheduledPayment $s, string $reason = 'user'): void
    {
        $s->status === 'active' && $s->forceFill(['status' => 'paused', 'paused_reason' => $reason, 'pause_notified_at' => $reason === 'user' ? now() : null])->save();
    }

    public static function resume(ScheduledPayment $s): void
    {
        if ($s->status === 'paused') {
            $s->forceFill(['status' => 'active', 'paused_reason' => null])->save();
            self::advance($s);
        }
    }

    /** "Not this time only": the next date is marked skipped and the schedule moves on. */
    public static function skip(ScheduledPayment $s): void
    {
        $date = self::nextDate($s);
        if ($s->status !== 'active' || ! $date) {
            return;
        }
        ScheduledPaymentRun::firstOrCreate(['scheduled_payment_id' => $s->id, 'run_date' => $date->toDateString()], ['status' => 'skipped']);
        self::advance($s, $date->copy()->addDay());
    }

    public static function cancel(ScheduledPayment $s): void
    {
        $s->forceFill(['status' => 'ended', 'next_run_at' => null])->save();
    }

    /** The payee is being deleted: every schedule to it ends (history kept, with the payee's name). */
    public static function cancelForPayee(Payee $p): int
    {
        return ScheduledPayment::where('payee_id', $p->id)->whereIn('status', ['active', 'paused'])->get()->each(fn ($s) => self::cancel($s))->count();
    }

    // ------------------------------------------------------------------ the unlucky account

    /** Frozen, disabled, or not verified enough to pay: schedules stop until it is sorted. */
    public static function restricted(User $user): bool
    {
        if ($user->frozen_at || $user->trashed() || $user->status === false) {
            return true;
        }
        $limits = config('pricing.limits.'.($user->kyc_level ?: 'none')) ?? config('pricing.limits.none');

        return ($limits['per_order'] ?? 0) <= 0;
    }

    // ------------------------------------------------------------------ one run

    /** Pay (auto-pay) one run, once. Never throws: a failure is kept on the run and retried on the retry slots. */
    public static function attempt(ScheduledPaymentRun $run, ?Carbon $now = null): void
    {
        $now ??= now();
        $run->refresh();
        if (! in_array($run->status, ['pending'], true) || ($run->next_attempt_at && $run->next_attempt_at->gt($now))) {
            return;
        }
        $s = $run->schedule;
        $user = $s->user;
        $orders = app(RampOrders::class);
        try {
            $order = $run->order_id ? RampOrder::find($run->order_id) : null;
            if (! $order || $order->status !== 'quoted' || $order->quote_expires_at->isPast()) {
                $d = (array) $s->destination;
                $order = $s->dest_type === 'sharet'
                    ? $orders->transfer($user, $d['handle'], (string) intdiv($s->amount, 100), 'Scheduled', null, \Ramsey\Uuid\Uuid::uuid5('b2d6f1a4-6c2e-4f0e-9d4b-5a3c1e7f8a20', "sched:{$s->id}:{$run->run_date->toDateString()}")->toString(), $s->tag, $s->category, $s->for_company_id)
                    : $orders->quote($user, $s->dest_type, $d, (string) intdiv($s->amount, 100), 'Scheduled', 'wallet', null, $s->tag, $s->category, $s->for_company_id);
                $run->forceFill(['order_id' => $order->id, 'status' => $order->status === 'quoted' ? 'pending' : 'paying'])->save();   // kept before any money moves
            }
            if ($order->status === 'quoted') {
                $run->forceFill(['order_id' => $order->id, 'status' => 'paying'])->save();
                $order = $orders->confirm($order);
                $order->final() || $order = $orders->refresh($order);   // a quick rail has already answered
            }
            self::settle($run->fresh(), $order->fresh());
        } catch (\Throwable $e) {
            $msg = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : 'Something went wrong on our side.';
            $e instanceof ValidationException || report($e);
            self::failed($run->fresh(), (string) $msg, $now);
        }
    }

    /** What the order's state means for the run. */
    public static function settle(ScheduledPaymentRun $run, RampOrder $order): void
    {
        if ($order->status === 'paid') {
            $run->forceFill(['status' => 'paid', 'failure' => null, 'notified_at' => $run->notified_at ?? now()])->save();
            $run->schedule->forceFill(['failure_count' => 0])->save();
        } elseif (in_array($order->status, ['failed', 'refunded', 'rejected', 'expired', 'refund_failed'], true)) {
            $run->forceFill(['status' => 'pending'])->save();   // nothing is left with the rail: wallet money is back, so the retry slots apply
            self::failed($run->fresh(), (string) ($order->failure ?: 'The payment did not go through.'), now());
        }   // paying / held: waits, and the next tick settles it
    }

    private static function failed(ScheduledPaymentRun $run, string $why, Carbon $now): void
    {
        $attempts = $run->attempts + 1;
        $slots = self::retrySlots($run);
        if ($attempts >= self::MAX_ATTEMPTS) {
            $run->forceFill(['attempts' => $attempts, 'status' => 'missed', 'failure' => Str::limit($why, 190), 'next_attempt_at' => null])->save();
            $run->schedule->increment('failure_count');

            return;
        }
        $at = $slots[$attempts - 1];
        $run->forceFill(['attempts' => $attempts, 'status' => 'pending', 'failure' => Str::limit($why, 190),
            'next_attempt_at' => $at->gt($now) ? $at : $now->copy()->addHour()])->save();
    }

    /** Attempt 2 at 18:00 on the day, attempt 3 at 08:00 the next morning. */
    private static function retrySlots(ScheduledPaymentRun $run): array
    {
        $day = Carbon::parse($run->run_date->toDateString(), self::TZ);

        return [$day->copy()->setTime(self::RETRY_HOUR, 0)->utc(), $day->copy()->addDay()->setTime(self::DUE_HOUR, 0)->utc()];
    }

    // ------------------------------------------------------------------ presenting

    public static function frequencyLabel(ScheduledPayment $s): string
    {
        return match ($s->frequency) {
            'once' => 'Once',
            'weekly' => 'Weekly',
            'every_n_weeks' => 'Every '.$s->interval.' weeks',
            'monthly_day' => 'Monthly on day '.($s->day ?: $s->start_date->day).($s->day >= 29 ? ' (or the last day)' : ''),
            'last_day_of_month' => 'Last day of the month',
            default => '',
        };
    }

    public static function present(ScheduledPayment $s): array
    {
        $next = self::nextDate($s);

        return [
            'id' => $s->id, 'payee_id' => $s->payee_id, 'payee' => $s->payee_name, 'initials' => Payees::initials($s->payee_name),
            'subtitle' => Payees::subtitle($s->dest_type, (array) $s->destination), 'amount' => Money::format($s->amount), 'amount_cents' => $s->amount,
            'tag' => $s->tag, 'for' => Payees::forLabel($s->user_id, $s->for_company_id), 'category' => $s->category, 'frequency' => $s->frequency, 'interval' => $s->interval, 'day' => $s->day,
            'frequency_label' => self::frequencyLabel($s), 'start_date' => $s->start_date->toDateString(),
            'end' => ['mode' => $s->end_mode, 'after' => $s->end_after, 'date' => $s->end_date?->toDateString()],
            'mode' => $s->mode, 'mode_label' => $s->mode === 'auto_pay' ? 'Auto-pay' : 'Remind me', 'status' => $s->status, 'paused_reason' => $s->paused_reason,
            'next_date' => $next?->toDateString(), 'next_label' => $next?->format('D j M'), 'days_until' => $next ? (int) now(self::TZ)->startOfDay()->diffInDays($next, false) : null,
            'failure_count' => $s->failure_count,
        ];
    }

    /**
     * The next $days days: every payment due (auto-pay and remind-me), the total, the balance, and what is short.
     * One schedule may fall due more than once in the window.
     */
    public static function upcoming(User $user, int $days = 30): array
    {
        $end = now(self::TZ)->startOfDay()->addDays($days);
        $items = [];
        foreach (ScheduledPayment::where('user_id', $user->id)->where('status', 'active')->get() as $s) {
            $d = self::nextDate($s);
            for ($i = 0; $d && $d->lte($end) && $i < 60; $i++) {
                $items[] = ['schedule' => self::present($s), 'date' => $d->toDateString(), 'label' => $d->format('D j M'), 'amount' => Money::format($s->amount), 'amount_cents' => $s->amount];
                $d = self::dateOnOrAfter($s, $d->copy()->addDay());
                if ($s->end_mode === 'after_n') {
                    break;   // the remaining count is unknown until each run exists: show the next one only
                }
            }
        }
        usort($items, fn ($a, $b) => [$a['date'], $a['schedule']['id']] <=> [$b['date'], $b['schedule']['id']]);
        $total = array_sum(array_column($items, 'amount_cents'));
        $balance = app(RampOrders::class)->walletBalance($user);
        $short = max(0, $total - $balance);

        return ['days' => $days, 'items' => $items, 'count' => count($items), 'total' => Money::format($total), 'total_cents' => $total,
            'balance' => Money::format($balance), 'short_by' => $short > 0 ? Money::format($short) : null, 'short_by_cents' => $short,
            'short_note' => $short > 0 ? 'Short by KES '.Money::format($short).' before '.($items ? Carbon::parse(end($items)['date'])->format('j M') : '').'. Add money any time before then.' : null];
    }

    /** The next scheduled bill, for Home. */
    public static function next(User $user): ?array
    {
        $s = ScheduledPayment::where('user_id', $user->id)->where('status', 'active')->whereNotNull('next_run_at')->orderBy('next_run_at')->first();

        return $s ? self::present($s) : null;
    }
}
