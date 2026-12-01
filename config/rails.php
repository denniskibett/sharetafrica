<?php

/*
| Payment rails (docs/v2/RAILS.md). Every external payment API is an adapter behind App\Integrations\Contracts\PaymentRail;
| credentials come from the encrypted integrations rows (App\Services\Integrations), never from code.
|
| Until Cashia and Daraja are integrated, `simulator` stands in for them: it behaves like a real PSP (pending, then
| succeeded / failed / unknown) so every journey, refund and ledger posting can be built and tested now.
*/

return [
    'default' => env('RAIL_DEFAULT', 'simulator'),

    // The rail that collects money for "Add money" (wallet top-ups). Lets real M-PESA collections run while payouts
    // stay on the default rail, e.g. RAIL_COLLECT=daraja before B2C credentials exist. Empty = the default rail.
    'collect' => env('RAIL_COLLECT'),
    // The rail that pays out (B2C / B2B), e.g. RAIL_PAYOUT=daraja once the initiator credentials are in. Empty = default.
    'payout' => env('RAIL_PAYOUT'),
    // While testing real collections on a live site, only these account emails use it (comma-separated); empty = all.
    'collect_only_for' => array_filter(array_map('trim', explode(',', (string) env('RAIL_COLLECT_ONLY_FOR', '')))),

    'adapters' => [
        'simulator' => App\Integrations\Simulator\SimulatorRail::class,
        // 'cashia' => App\Integrations\Cashia\CashiaRail::class,   (to integrate)
        'cloud9' => App\Integrations\Cloud9\Cloud9Rail::class,   // Cloud9 wallets API: STK push, B2C, B2B, bank paybills (docs/v2/RAILS.md)
        'daraja' => App\Integrations\Daraja\DarajaRail::class,     // collections (STK push); payouts need B2C credentials
    ],

    // Ledger accounts that mirror each rail's real money: where collections land and where payouts leave from.
    'accounts' => [
        'simulator' => ['collect' => '1130', 'payout' => '1130'],
        'cashia' => ['collect' => '1130', 'payout' => '1130'],
        'gladys' => ['collect' => '1140', 'payout' => '1140'],
        // collections land in the paybill's working account, payouts leave its utility account (move float between
        // them in the M-PESA portal, then record it: php artisan ledger:float 1110 1120 <amount>)
        'daraja' => ['collect' => '1110', 'payout' => env('RAIL_DARAJA_PAYOUT_ACCOUNT', '1120')],
        // Sharet's own MAIN KES wallet at Cloud9 takes deposits and pays out (one balance, no float transfer needed)
        'cloud9' => ['collect' => '1160', 'payout' => '1160'],
    ],

    'simulator' => [
        // seconds before a simulated request settles (0 in tests)
        'delay' => (int) env('RAIL_SIMULATOR_DELAY', 3),
        // Outcomes by the last four digits of the number (payer for collections, recipient for payouts):
        //   0000 → fails · 9999 → no answer for the first 2 status checks, then succeeds · anything else → succeeds
        'fail_suffix' => '0000',
        'slow_suffix' => '9999',
        'slow_checks' => 2,
        // a demo on the live server needs this on purpose; it never moves real money
        'allow_in_production' => (bool) env('RAIL_SIMULATOR_IN_PRODUCTION', false),
    ],

    // Rails that answer by callback: no status query until this many seconds have passed without one, so the callback
    // (with the full payload and the real receipt) decides, and a query never answers while the customer is on the PIN.
    'callback_wait' => ['daraja' => 60, 'cloud9' => 60],

    // Sharet's own M-PESA paybill is Cloud9's backup (you decided, 1 Dec): it takes over when Cloud9 refuses a payment, or
    // fails a payout it had accepted (resent once, never twice). Cloud9 carries everything else, and new payments go back
    // to it by themselves. The sys admin switches the backup on or off on Payment rails (System setting rails.backup);
    // payouts use the paybill only once it has its initiator and security credential. A route's own fallback wins.
    'collect_fallback' => env('RAIL_COLLECT_FALLBACK', 'daraja'),
    // Sharet's own paybills: money arriving from one of them is a move between Sharet's rails, not a customer's
    'own_paybills' => array_filter(array_map('trim', explode(',', (string) env('SHARET_PAYBILLS', '4339173')))),
    'payout_fallback' => env('RAIL_PAYOUT_FALLBACK', 'daraja'),

    // Where Cloud9 sends webhooks. Empty = this site's own /rails/cloud9/callback. A laptop copy sets the live URL here
    // (Cloud9 refuses non-public addresses) and settles its payments by status checks.
    'cloud9_callback_url' => env('CLOUD9_CALLBACK_URL'),
    // cloud9:watch (every 10 minutes): warn when what 1160 can still pay out drops below this (cents), and alert when
    // Cloud9's balance and the books differ by more than the tolerance (cents) on two runs in a row
    'cloud9_low_float' => (int) env('CLOUD9_LOW_FLOAT', 500_000),
    'cloud9_gap_tolerance' => (int) env('CLOUD9_GAP_TOLERANCE', 100),
    // A payment the rail still calls pending is asked about every minute for its first 10 checks, then one minute
    // less often each time, up to this many minutes apart (a stuck payout no longer costs one API call a minute)
    'status_check_max_minutes' => 15,

    // Cloud9 carries every payment once its key is in Integrations › Cloud9 (routes on Payment rails still win)
    'prefer_cloud9' => (bool) env('RAIL_PREFER_CLOUD9', true),

    // Payments still waiting this long get a status check from `ramp:resolve` (never a blind retry).
    'status_check_after_seconds' => 60,
];
