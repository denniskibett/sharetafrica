<?php

namespace App\Support;

use App\Mail\SharetMail;
use App\Models\MessageLog;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * An SMS that KenyaSMS refused or could not deliver (e.g. Airtel: SHARETENT not registered there) goes by email
 * instead, when the phone belongs to a Sharet user with an email. Once per message (meta.email_fallback). Skipped when
 * that person had an email from us within 15 minutes either side (receipts and KYC reminders go by both), and for
 * sign-in codes (TwoFactor sends those by email first already).
 */
final class SmsFallback
{
    public const SKIP_KINDS = ['2fa:', 'sms-test:'];

    public const RECENT_MINUTES = 15;

    public static function email(?MessageLog $log, ?string $phone = null, ?string $text = null): bool
    {
        try {
            $phone ??= $log?->to;
            $text ??= $log?->meta['text'] ?? null;
            $kind = (string) $log?->kind;
            if (! $phone || ! $text || ($log && ! empty($log->meta['email_fallback'])) || \App\Sandbox\Sandbox::active()) {
                return false;
            }
            foreach (self::SKIP_KINDS as $skip) {
                if (str_starts_with($kind, $skip)) {
                    return false;
                }
            }
            $user = User::where('phone', Identity::normalisePhone($phone))->first();
            if (! $user || ! $user->email) {
                $log?->forceFill(['meta' => array_merge($log->meta ?? [], ['email_fallback' => 'no email on file', 'text' => null])])->save();

                return false;
            }
            $at = $log?->triggered_at ?? now();   // an email to them 15 minutes either side (the receipt follows the SMS)
            $already = MessageLog::where('channel', 'email')->where('to', 'like', '%'.$user->email.'%')
                ->whereBetween('triggered_at', [$at->copy()->subMinutes(self::RECENT_MINUTES), $at->copy()->addMinutes(self::RECENT_MINUTES)])->exists();
            if (! $already) {
                Mail::to($user->email)->send(self::message($user, $text));
            }
            $log?->forceFill(['meta' => array_merge($log->meta ?? [], ['email_fallback' => $already ? 'already emailed' : now()->toIso8601String(), 'text' => null])])->save();

            return ! $already;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public static function message(User $user, string $text): SharetMail
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));

        return new SharetMail('A message from Sharet', [
            'preheader' => $lines[0] ?? '',
            'eyebrow' => 'Sharet',
            'heading' => 'We could not text you, so here it is by email.',
            'lines' => $lines,
            'after' => ['Our SMS did not reach '.self::masked($user->phone).'. If that number is wrong, update it in your profile.'],
        ]);
    }

    private static function masked(?string $phone): string
    {
        $d = preg_replace('/\D/', '', (string) $phone);

        return strlen($d) >= 6 ? '0'.substr($d, 3, 3).'…'.substr($d, -2) : 'your phone';
    }
}
