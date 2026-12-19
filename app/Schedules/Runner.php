<?php

namespace App\Schedules;

use App\Models\RampOrder;
use App\Models\ScheduledPayment;
use App\Models\ScheduledPaymentRun;
use App\Ramp\RampOrders;
use Illuminate\Support\Carbon;

/**
 * `schedules:run`, every 15 minutes. Idempotent: every step looks at what already happened (run rows are unique per
 * schedule and date), so a second run in the same minute does nothing.
 */
final class Runner
{
    public static function tick(?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $out = ['paused' => 0, 'noticed' => 0, 'due' => 0, 'retried' => 0, 'notified' => 0];

        $out['paused'] = self::pauseRestricted();
        $out['noticed'] = self::dayBeforeNotices($now);
        $out['due'] = self::startDue($now);
        $out['retried'] = self::retryAndSettle($now);
        $out['notified'] = self::outcomeNotices($now);

        return $out;
    }

    /** A frozen or restricted account pays nothing: every active schedule is paused. */
    private static function pauseRestricted(): int
    {
        $n = 0;
        ScheduledPayment::where('status', 'active')->with('user')->get()->groupBy('user_id')->each(function ($list) use (&$n) {
            if ($list->first()->user && Schedules::restricted($list->first()->user)) {
                $list->each(function ($s) use (&$n) {
                    Schedules::pause($s, 'account_restricted');
                    $n++;
                });
            }
        });

        return $n;
    }

    private static function dayBeforeNotices(Carbon $now): int
    {
        if (Notices::quiet($now)) {
            return 0;
        }
        $tomorrow = $now->copy()->setTimezone(Schedules::TZ)->addDay()->startOfDay();
        $n = 0;
        ScheduledPayment::where('status', 'active')->whereBetween('next_run_at', [Schedules::dueAt($tomorrow), Schedules::dueAt($tomorrow)->addHours(23)])
            ->where(fn ($q) => $q->whereNull('notified_for')->orWhere('notified_for', '<>', $tomorrow->toDateString()))->with('user')->get()
            ->each(function (ScheduledPayment $s) use ($now, $tomorrow, &$n) {
                $balance = app(RampOrders::class)->walletBalance($s->user);
                $fee = 0;
                try {
                    $fee = \App\Ramp\Pricing::quote($s->amount, null, $s->user)['total'] - $s->amount;
                } catch (\Throwable) {
                }
                $s->forceFill(['notified_for' => $tomorrow->toDateString()])->save();   // before sending: never twice
                Notices::dayBefore($s, $balance, $tomorrow, $s->amount + max(0, $fee));
                $n++;
            });

        return $n;
    }

    /** Dates that have come: one run row each (the unique key makes this safe), then remind-me or the first auto-pay attempt. */
    private static function startDue(Carbon $now): int
    {
        $n = 0;
        ScheduledPayment::where('status', 'active')->where('next_run_at', '<=', $now)->with('user')->orderBy('next_run_at')->get()->each(function (ScheduledPayment $s) use (&$n, $now) {
            $date = Schedules::nextDate($s);
            $created = false;
            try {
                $run = ScheduledPaymentRun::firstOrCreate(['scheduled_payment_id' => $s->id, 'run_date' => $date->toDateString()], ['status' => $s->mode === 'auto_pay' ? 'pending' : 'reminded']);
                $created = $run->wasRecentlyCreated;
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                return;   // a parallel tick took it
            }
            Schedules::advance($s, $date->copy()->addDay());   // the date is taken; the schedule moves on whatever happens next
            if (! $created) {
                return;
            }
            $n++;
            if ($s->mode === 'remind_me') {
                Notices::remind($s);
                $run->forceFill(['notified_at' => now()])->save();
            } else {
                Schedules::attempt($run, $now);
            }
        });

        return $n;
    }

    /** Auto-pay runs waiting for a retry slot or for their order to finish. */
    private static function retryAndSettle(Carbon $now): int
    {
        $n = 0;
        ScheduledPaymentRun::whereIn('status', ['pending', 'paying'])->where('attempts', '<', Schedules::MAX_ATTEMPTS)->with('schedule.user')->get()->each(function ($run) use ($now, &$n) {
            if ($run->status === 'paying') {
                $order = $run->order_id ? RampOrder::find($run->order_id) : null;
                $order && Schedules::settle($run, $order);

                return;
            }
            if ($run->next_attempt_at && $run->next_attempt_at->lte($now) && $run->attempts > 0) {
                if (Schedules::restricted($run->schedule->user)) {
                    return;   // paused by pauseRestricted; the run waits
                }
                Schedules::attempt($run, $now);
                $n++;
            }
        });

        return $n;
    }

    /** The person hears about a missed payment (and a pause) in waking hours. */
    private static function outcomeNotices(Carbon $now): int
    {
        if (Notices::quiet($now)) {
            return 0;
        }
        $n = 0;
        ScheduledPaymentRun::where('status', 'missed')->whereNull('notified_at')->with('schedule.user')->get()->each(function ($run) use (&$n) {
            $run->forceFill(['notified_at' => now()])->save();
            Notices::missed($run->schedule, $run->run_date->toDateString(), $run->failure);
            $n++;
        });
        ScheduledPayment::where('status', 'paused')->where('paused_reason', 'account_restricted')->whereNull('pause_notified_at')->with('user')->get()
            ->groupBy('user_id')->each(function ($list) use (&$n) {
                $list->each(fn ($s) => $s->forceFill(['pause_notified_at' => now()])->save());
                Notices::paused($list->first());
                $n++;
            });

        return $n;
    }
}
