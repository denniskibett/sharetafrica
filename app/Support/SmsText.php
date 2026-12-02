<?php

namespace App\Support;

use App\Ledger\Money;
use App\Models\User;

/**
 * How Sharet's SMS read (you decided, 2 Dec): warm and personal ("Hi Dennis, your transfer of KES … was successful"),
 * one fact per line (fee, current balance, Sharet's reference, the network's), a friendly close with the person's own
 * invite link. Every message is written in the standard SMS alphabet only: one character outside it (·, •, ›, ’, “)
 * turns the whole SMS into Unicode, cut at 70 characters a part instead of 160 and laid out badly on many phones.
 */
final class SmsText
{
    /** Characters outside the standard SMS alphabet, as the nearest plain ones. */
    private const PLAIN = ['·' => '-', '•' => '*', '›' => '>', '‹' => '<', '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-',
        '…' => '...', '→' => '>', '←' => '<', "\u{00A0}" => ' ', '✓' => 'OK', '₹' => 'Rs', '€' => 'EUR'];

    public static function plain(string $text): string
    {
        $text = strtr($text, self::PLAIN);
        // anything still outside the alphabet (emoji, accents the alphabet lacks): dropped rather than forcing Unicode
        $text = preg_replace('/[^\x{000A}\x{000D}\x{0020}-\x{007E}£¥èéùìòÇØøÅåÄÖÑÜ§äöñüà¡¿ÆæßÉ]/u', '', $text);

        return trim(preg_replace("/[ \t]+/", ' ', $text));
    }

    public static function firstName(?User $user): ?string
    {
        $first = $user ? trim(strtok((string) $user->name, ' ')) : '';

        return $first !== '' ? ucfirst(mb_strtolower($first)) : null;
    }

    public static function kes(int $cents): string
    {
        return 'KES '.Money::format($cents);
    }

    /** "Enjoy Sharet! Invite friends: sharet.africa/j/<their @name>", or the plain site for someone without one. */
    public static function close(?User $user): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'sharet.africa';

        $code = $user && ! $user->is_business_wallet ? self::inviteCode($user) : null;

        return $code ? "Enjoy Sharet! Invite friends: {$host}/j/{$code}" : "Enjoy Sharet! {$host}";
    }

    /** The person's short invite code (5 characters, no look-alikes such as 0/O or 1/I), made on first use. */
    public static function inviteCode(User $user): ?string
    {
        try {
            $fresh = $user->fresh() ?? $user;   // never a stale copy
            if ($fresh->invite_code) {
                return $fresh->invite_code;
            }
            for ($i = 0; $i < 10; $i++) {
                $code = substr(str_shuffle(str_repeat('ABCDEFGHJKLMNPQRSTUVWXYZ23456789', 5)), 0, 5);
                if (! User::where('invite_code', $code)->exists()) {
                    $fresh->forceFill(['invite_code' => $code])->save();

                    return $code;
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return null;
    }

    /** Lines joined one per line, empty ones left out. */
    public static function lines(array $lines): string
    {
        return implode("\n", array_values(array_filter($lines, fn ($l) => $l !== null && $l !== '')));
    }
}
