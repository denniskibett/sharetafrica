<?php

namespace App\Support;

/**
 * Who, where, when and how for anything that moves or reclassifies money by hand, kept on the record itself (a ledger
 * journal's meta, a move logged outside Sharet, money placed from suspense), so nothing is ever handled lightly or
 * left unexplained: the person (signed in, or the server account running a command), how (web or command), the
 * address and browser, the server, the time in UTC and Nairobi, and anything the caller adds.
 */
final class Provenance
{
    public static function capture(array $extra = []): array
    {
        $user = auth()->user();
        $cli = app()->runningInConsole();

        return array_filter([
            'by_user_id' => $user?->id,
            'by_name' => $user?->name,
            'via' => $cli ? 'command' : 'web',
            'command' => $cli ? implode(' ', array_slice($_SERVER['argv'] ?? [], 1, 2)) : null,
            'server_account' => $cli ? get_current_user() : null,
            'ip' => $cli ? null : request()->ip(),
            'user_agent' => $cli ? null : mb_substr((string) request()->userAgent(), 0, 160),
            'host' => gethostname() ?: null,
            'app' => parse_url((string) config('app.url'), PHP_URL_HOST),
            'at_utc' => now()->utc()->toIso8601String(),
            'at_nairobi' => now('Africa/Nairobi')->format('Y-m-d H:i:s'),
        ], fn ($v) => $v !== null && $v !== '') + $extra;
    }

    /** Cloud9 as it stands right now: environment, wallet and live balance (null fields when it can't be read). */
    public static function cloud9(): array
    {
        try {
            $rail = app(\App\Integrations\Cloud9\Cloud9Rail::class);
            $c = $rail->credentials();
            $id = $rail->mainWalletId();
            $w = collect((array) $rail->http()->timeout(10)->get('wallets/')->json('results'))->firstWhere('wallet_id', $id);

            return ['cloud9' => array_filter(['environment' => $c['environment'] ?? 'sandbox', 'wallet_id' => $id,
                'current_balance' => $w['current_balance'] ?? null, 'available_balance' => $w['available_balance'] ?? null, 'read_at' => now()->utc()->toIso8601String()])];
        } catch (\Throwable $e) {
            return ['cloud9' => ['unreadable' => mb_substr($e->getMessage(), 0, 120)]];
        }
    }
}
