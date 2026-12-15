<?php

namespace App\Support;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Str;

/**
 * Two-step sign-in for staff (you decided, 15 Dec): an authenticator app (Google Authenticator, Microsoft
 * Authenticator, 1Password…) gives a 6-digit code that changes every 30 seconds (TOTP, RFC 6238). Backup: a one-time
 * code sent to their email, or by SMS only when they have no email (SMS costs money). Eight one-time recovery codes
 * cover a lost phone; a super admin can also reset another staff member's two-step sign-in.
 * Secret and recovery codes are stored encrypted (users.two_factor_secret, two_factor_recovery_codes).
 */
final class TwoFactor
{
    public const SESSION = 'two_factor_passed_at';

    private const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function enabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null && filled($user->two_factor_secret);
    }

    /** A new secret for setup (kept unconfirmed until the first code checks out). */
    public static function newSecret(): string
    {
        $bytes = random_bytes(20);
        $bits = '';
        foreach (str_split($bytes) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn ($chunk) => self::B32[bindec(str_pad($chunk, 5, '0'))], str_split($bits, 5)));
    }

    public static function secret(User $user): ?string
    {
        return rescue(fn () => $user->two_factor_secret ? decrypt($user->two_factor_secret) : null, null, false);
    }

    /** The code for a secret at a moment (30-second steps). */
    public static function code(string $secret, ?int $time = null): string
    {
        $key = '';
        $bits = implode('', array_map(fn ($c) => str_pad(decbin(strpos(self::B32, $c)), 5, '0', STR_PAD_LEFT), str_split(strtoupper($secret))));
        foreach (str_split($bits, 8) as $byte) {
            strlen($byte) === 8 && $key .= chr(bindec($byte));
        }
        $counter = intdiv($time ?? time(), 30);
        $hash = hash_hmac('sha1', pack('N2', $counter >> 32, $counter & 0xFFFFFFFF), $key, true);
        $o = ord($hash[19]) & 0xF;
        $n = ((ord($hash[$o]) & 0x7F) << 24) | (ord($hash[$o + 1]) << 16) | (ord($hash[$o + 2]) << 8) | ord($hash[$o + 3]);

        return str_pad((string) ($n % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** A code is good for its 30 seconds and one step either side (phone clocks drift). */
    public static function verifyCode(string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) {
            return false;
        }
        foreach ([-30, 0, 30] as $shift) {
            if (hash_equals(self::code($secret, time() + $shift), $code)) {
                return true;
            }
        }

        return false;
    }

    public static function uri(User $user, string $secret): string
    {
        return 'otpauth://totp/'.rawurlencode('Sharet:'.$user->email).'?secret='.$secret.'&issuer=Sharet&digits=6&period=30';
    }

    public static function qrSvg(string $uri): string
    {
        return (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd)))->writeString($uri);
    }

    /** Turn it on after the first good code. Returns the recovery codes, shown once. */
    public static function confirm(User $user, string $secret): array
    {
        $codes = collect(range(1, 8))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill([
            'two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(array_map(fn ($c) => hash('sha256', $c), $codes)),
        ])->save();
        \App\Security\Lockdown::log('two-step sign-in turned on', ['user' => $user->id]);

        return $codes;
    }

    /** A code from the app, or a recovery code (used once). */
    public static function check(User $user, string $input): bool
    {
        $secret = self::secret($user);
        if (($secret && self::verifyCode($secret, $input)) || self::checkSentCode($user, $input)) {
            return true;
        }
        $hash = hash('sha256', strtoupper(trim($input)));
        $left = rescue(fn () => (array) decrypt($user->two_factor_recovery_codes), [], false);
        if (in_array($hash, $left, true)) {
            $user->forceFill(['two_factor_recovery_codes' => encrypt(array_values(array_diff($left, [$hash])))])->save();
            \App\Security\Lockdown::log('two-step sign-in recovery code used', ['user' => $user->id, 'left' => count($left) - 1]);

            return true;
        }

        return false;
    }

    // ---------------------------------------------------------------- backup: a code by email (SMS only without an email)

    public const SENT_TTL_MINUTES = 10;

    /** Send a one-time code to the staff member's email, or by SMS when they have no email (SMS costs money). Returns where it went. */
    public static function sendCode(User $user): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        \Illuminate\Support\Facades\Cache::put('2fa-code:'.$user->id, ['hash' => hash_hmac('sha256', $code, (string) config('app.key')), 'tries' => 0], now()->addMinutes(self::SENT_TTL_MINUTES));
        if (filled($user->email)) {
            \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Mail\SharetMail("{$code} is your Sharet staff sign-in code", [
                'preheader' => 'Your staff sign-in code. It expires in '.self::SENT_TTL_MINUTES.' minutes.', 'eyebrow' => 'Staff sign-in', 'heading' => $code,
                'lines' => ['Enter this code to open Sharet staff pages. It expires in '.self::SENT_TTL_MINUTES.' minutes.', 'Nobody at Sharet will ever ask you for it.'],
                'after' => ['Did not try to sign in? Someone may have your password: change it now and tell the team.'],
            ]));
            \App\Security\Lockdown::log('two-step sign-in code sent', ['user' => $user->id, 'by' => 'email']);

            return 'your email '.preg_replace('/(?<=.).(?=[^@]*@)/', '•', $user->email);
        }
        $phone = \App\Integrations\Sms\Sms::msisdn((string) $user->phone);
        $phone && \App\Integrations\Sms\Sms::send($phone, "Sharet staff sign-in code: {$code}. It expires in ".self::SENT_TTL_MINUTES.' minutes. Never share it.', '2fa:'.$user->id.':'.now()->timestamp);
        \App\Security\Lockdown::log('two-step sign-in code sent', ['user' => $user->id, 'by' => 'sms']);

        return $phone ? 'your phone ending '.substr($phone, -3) : 'nowhere: add an email or phone to your account';
    }

    public static function checkSentCode(User $user, string $input): bool
    {
        $key = '2fa-code:'.$user->id;
        $entry = \Illuminate\Support\Facades\Cache::get($key);
        if (! $entry || $entry['tries'] >= 5) {
            return false;
        }
        if (hash_equals($entry['hash'], hash_hmac('sha256', preg_replace('/\D/', '', $input), (string) config('app.key')))) {
            \Illuminate\Support\Facades\Cache::forget($key);

            return true;
        }
        $entry['tries']++;
        \Illuminate\Support\Facades\Cache::put($key, $entry, now()->addMinutes(self::SENT_TTL_MINUTES));

        return false;
    }

    public static function reset(User $user, User $by): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        \App\Security\Lockdown::log('two-step sign-in reset', ['user' => $user->id, 'by' => $by->id]);
    }
}
