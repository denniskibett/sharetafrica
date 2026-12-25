<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * A greeting to every user (emails:christmas): who may get it, who already did, and the signed Unsubscribe link.
 * Unsubscribing stops greetings only; receipts, codes and other account emails still go.
 */
final class Greeting
{
    public const CHRISTMAS = 'christmas-2026';

    /** People still to email: verified email, not a business's wallet account, not rejected, suspended, frozen or switched off, not opted out, not sent yet. */
    public static function audience(string $greeting): Builder
    {
        return User::query()->where('is_business_wallet', false)->where('status', true)->whereNull('frozen_at')
            ->whereNotIn('onboarding_status', ['rejected', 'suspended'])
            ->whereNotNull('users.email_verified_at')->whereNotNull('users.email')->where('users.email', '!=', '')
            ->whereNotExists(fn ($q) => $q->from('email_opt_outs')->whereColumn('email_opt_outs.user_id', 'users.id'))
            ->whereNotExists(fn ($q) => $q->from('greeting_sends')->where('greeting', $greeting)->whereColumn('greeting_sends.user_id', 'users.id'));
    }

    /** Signed, no expiry. User 0 is the sample link in a test email: it opens the page and changes nothing. */
    public static function unsubscribeUrl(int $userId): string
    {
        return URL::signedRoute('email.unsubscribe', ['user' => $userId]);
    }

    /** Mail apps show their own Unsubscribe button from these (RFC 8058). */
    public static function headers(string $url): array
    {
        return ['List-Unsubscribe' => '<'.$url.'>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
    }

    public static function optOut(User $user, string $via = 'link'): void
    {
        DB::table('email_opt_outs')->insertOrIgnore(['email' => self::clean((string) $user->email), 'user_id' => $user->id, 'via' => $via, 'created_at' => now()]);
    }

    public static function optedOut(string $email): bool
    {
        return DB::table('email_opt_outs')->where('email', self::clean($email))->exists();
    }

    /** Marks this address as sent before sending. False when it already was, so two runs at once can't both email it. */
    public static function claim(string $greeting, User $user): bool
    {
        return DB::table('greeting_sends')->insertOrIgnore(['greeting' => $greeting, 'email' => self::clean($user->email), 'user_id' => $user->id, 'created_at' => now()]) === 1;
    }

    /** The email did not go out: a later run tries again. */
    public static function release(string $greeting, User $user): void
    {
        DB::table('greeting_sends')->where('greeting', $greeting)->where('email', self::clean($user->email))->delete();
    }

    private static function clean(string $email): string
    {
        return strtolower(trim($email));
    }
}
