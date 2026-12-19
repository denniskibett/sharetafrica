<?php

namespace App\Schedules;

use App\Integrations\Sms\Sms;
use App\Mail\SharetMail;
use App\Models\ScheduledPayment;
use App\Models\User;
use App\Support\SmsText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * What Sharet tells a person about their schedules and budgets. Push is not on the web, so it is an SMS (KenyaSMS, the
 * standard SMS alphabet) and an email in the same warm style as payment messages. Quiet hours: nothing goes out from
 * 21:00 to 08:00 Nairobi; the next tick sends it. A failure here never touches money.
 */
final class Notices
{
    public const QUIET_FROM = 21;

    public const QUIET_TO = 8;

    public static function quiet(?Carbon $now = null): bool
    {
        $h = ($now ?? now())->copy()->setTimezone(Schedules::TZ)->hour;

        return $h >= self::QUIET_FROM || $h < self::QUIET_TO;
    }

    /** "KES 15,000" (whole shillings) or "KES 9,200.50". */
    public static function kes(int $cents): string
    {
        return 'KES '.number_format($cents / 100, $cents % 100 ? 2 : 0);
    }

    /** Both channels. $key makes the SMS send once. Returns whether anything was tried. */
    public static function send(User $user, string $key, string $subject, string $heading, array $lines, ?array $button = null): bool
    {
        try {
            $hi = ($n = SmsText::firstName($user)) ? "Hi {$n}, " : 'Hi, ';
            $phone = filled($user->phone) ? Sms::msisdn((string) $user->phone) : null;
            $sms = array_values($lines);
            $sms[0] = $hi.$sms[0];
            $phone && Sms::send($phone, SmsText::lines([...$sms, $button ? $button['url'] : null, SmsText::close($user)]), $key);
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            filled($user->email) && Mail::to($user->email)->send(SharetMail::notice($subject, $heading, $lines, $button));
        } catch (\Throwable $e) {
            report($e);
        }

        return true;
    }

    private static function what(ScheduledPayment $s): string
    {
        return self::kes($s->amount).' '.($s->category ? mb_strtolower($s->category).' ' : '').'to '.$s->payee_name;
    }

    /** The day before: amount, who, and the gap in plain words. */
    public static function dayBefore(ScheduledPayment $s, int $balance, Carbon $date, int $total): void
    {
        $user = $s->user;
        $line1 = self::what($s).' tomorrow'.($s->mode === 'remind_me' ? '. We will remind you to pay.' : '.');
        if ($s->mode === 'auto_pay') {
            $line2 = match (true) {
                $balance >= $total => 'Balance '.self::kes($balance).'. You are covered.',
                $balance >= $s->amount => 'Balance '.self::kes($balance).'. Add '.self::kes($total - $balance).' to cover the fee so it goes through.',
                default => 'Balance '.self::kes($balance).'. Add '.self::kes($s->amount - $balance).' so it goes through.',   // the fee is shown when the payment is made
            };
        } else {
            $line2 = 'Balance '.self::kes($balance).'.';
        }
        $covered = $balance >= $total;
        $button = ['label' => $covered ? 'Open Sharet' : 'Add money', 'url' => route('dashboard', ['panel' => $covered ? 'send' : 'add'])];
        self::send($user, "sched-notice:{$s->id}:{$date->toDateString()}", 'Tomorrow: '.self::what($s), ucfirst(self::what($s)).' tomorrow', [$line1, $line2, 'Skip once or pause it in Scheduled payments.'], $button);
    }

    /** Remind-me day: a link that opens the money panel ready to pay. */
    public static function remind(ScheduledPayment $s): void
    {
        self::send($s->user, "sched-remind:{$s->id}:".now(Schedules::TZ)->toDateString(), 'Time to pay '.$s->payee_name, 'Time to pay '.$s->payee_name,
            [self::what($s).' is due today.', 'Tap to open it ready to pay. You approve with your PIN.'],
            ['label' => 'Pay now', 'url' => route('scheduled.open', $s->id)]);
    }

    public static function missed(ScheduledPayment $s, string $date, ?string $why): void
    {
        self::send($s->user, "sched-missed:{$s->id}:{$date}", 'We could not pay '.$s->payee_name, 'We could not pay '.$s->payee_name,
            [self::what($s).' did not go through'.($why ? ' ('.rtrim($why, '.').')' : '').'. Nothing was taken.', 'We tried three times. Add money and pay it yourself, or it will try again next time.'],
            ['label' => 'Pay now', 'url' => route('scheduled.open', $s->id)]);
    }

    public static function paused(ScheduledPayment $s): void
    {
        self::send($s->user, "sched-paused:{$s->id}:".now()->format('Ymd'), 'Your scheduled payments are paused', 'Your scheduled payments are paused',
            ['Your account is restricted, so we paused your scheduled payments, including '.self::what($s).'.', 'Nothing was taken. Turn them on again once your account is open.']);
    }
}
