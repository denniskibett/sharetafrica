<?php

/*
 * Phase 2 · Business and Trade in the app. Sample figures: confirm before real customers (docs/v2/DECISIONS-FOR-APPROVAL.md §0f).
 * Amounts in cents.
 */
return [
    // A batch above this needs two different checkers (canvas: "above [LIMIT] two checkers")
    'two_checkers_above' => (int) env('BUSINESS_TWO_CHECKERS_ABOVE', 100_000_000),      // KES 1,000,000.00
    // A first payment to someone new waits this long unless the owner approves the batch
    'new_payee_hours' => (int) env('BUSINESS_NEW_PAYEE_HOURS', 24),
    'max_lines' => 500,
    // Connecting a platform (Breve, scharge…) to the business wallet (docs/v2/INTEGRATION.md §6). Owner's decision (Dec 2026):
    //  - connect_roles: who may connect the business wallet, and see and disconnect its connections in Business settings:
    //    the owner and the business's admins. Sharet's team roles are owner, maker, checker, viewer (App\Business\Team);
    //    there is no admin flag, so "admin" is the checker, the only role besides the owner that may approve payments.
    //  - connect_payout_approvals: how many different people (owner or checker) a payout connection needs; collect-only needs one.
    //  - connect_single_approver_when_sole_member: a business with only one person who could approve (e.g. a sole owner,
    //    with no checker) gets a payout connection on that one approval. Two or more approvers: the full count applies.
    //  - No spending cap on a connection for now (a checker's approval limit does not cap it either).
    'connect_roles' => ['owner', 'checker'],
    'connect_payout_approvals' => (int) env('BUSINESS_CONNECT_PAYOUT_APPROVALS', 2),
    'connect_single_approver_when_sole_member' => (bool) env('BUSINESS_CONNECT_SINGLE_APPROVER_WHEN_SOLE', true),
    // A checker added without a limit of their own approves up to this
    'default_checker_limit' => (int) env('BUSINESS_DEFAULT_CHECKER_LIMIT', 50_000_000),   // KES 500,000.00

    'trade' => [
        // One LPO / invoice payment, wallet to wallet
        'max_order' => (int) env('TRADE_MAX_ORDER', 1_000_000_000),                       // KES 10,000,000.00
        'terms' => ['on_delivery' => 'Pay on delivery', '30_days' => '30 days', '60_days' => '60 days'],
        // Payments abroad: currencies a supplier abroad can be quoted in, and the partner that pays them. None is signed
        // yet (Cloud9 is KES only; abroad needs a bank partner for SWIFT, or a mobile-money partner for UGX/TZS/RWF), so
        // a quote can be locked but never paid. Set a currency's partner only once one is live.
        'abroad' => [
            'USD' => ['countries' => ['US', 'CN', 'AE', 'IN', 'GB', 'ZA', 'UG', 'TZ', 'RW'], 'partner' => null, 'needs' => 'a bank partner for SWIFT'],
            'UGX' => ['countries' => ['UG'], 'partner' => null, 'needs' => 'a payout partner in Uganda'],
            'TZS' => ['countries' => ['TZ'], 'partner' => null, 'needs' => 'a payout partner in Tanzania'],
            'RWF' => ['countries' => ['RW'], 'partner' => null, 'needs' => 'a payout partner in Rwanda'],
        ],
        // Trade finance (lenders offering on an invoice): off until lender agreements and a credit licence check exist
        'finance' => false,
    ],
];
