<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| Sharet API (prefix /api). Authenticate with "Authorization: Bearer sk_test_…" from Dashboard › API keys.
*/

// Reference FX rates for display (Safaricom's rate, no margin): public, read-only, nothing is quoted (docs/v2/FX.md)
Route::get('v1/fx/rates', \App\Http\Controllers\Api\V1\FxRatesController::class)->middleware('throttle:60,1,api-fx-rates')->name('api.v1.fx.rates');

Route::prefix('v1')->middleware(['api.key', 'throttle:60,1,api-v1'])->group(function () {
    // Check a key works: returns which key and environment it is
    Route::get('/me', function (Request $request) {
        $key = $request->attributes->get('api_key');

        return response()->json([
            'key' => $key->name,
            'environment' => $key->environment,
            'company' => $key->company?->name,
        ]);
    });

    // Accounts and quotes: nothing here moves money (docs/v2/INTEGRATION.md §1, §7, §9)
    Route::middleware('api.scope:read')->controller(\App\Http\Controllers\Api\V1\AccountsController::class)->group(function () {
        Route::get('/accounts/me', 'me')->name('api.v1.accounts.me');
        Route::get('/accounts/resolve', 'resolve')->name('api.v1.accounts.resolve');
        Route::post('/quotes', 'quote')->name('api.v1.quotes');
    });

    // Payments out: "payout" scope, Idempotency-Key, and api.money.* so the ledger freeze stops them (§4)
    Route::controller(\App\Http\Controllers\Api\V1\PaymentsController::class)->group(function () {
        Route::post('/payments', 'store')->middleware(['api.scope:payout', \App\Http\Middleware\Idempotent::class])->name('api.money.v1.payments.store');
        Route::get('/payments/{id}', 'show')->middleware('api.scope:read')->name('api.v1.payments.show');
    });

    // Batch settlements: many payments in one call; live batches over the threshold wait for a second approver (§4)
    Route::controller(\App\Http\Controllers\Api\V1\SettlementsController::class)->group(function () {
        Route::post('/settlements', 'store')->middleware(['api.scope:payout', \App\Http\Middleware\Idempotent::class])->name('api.money.v1.settlements.store');
        Route::get('/settlements/{id}', 'show')->middleware('api.scope:read')->name('api.v1.settlements.show');
    });

    // Payment requests: money in (§3). Creating one moves nothing; paying happens on the hosted page.
    Route::controller(\App\Http\Controllers\Api\V1\PaymentRequestsController::class)->group(function () {
        Route::post('/payment-requests', 'store')->middleware(['api.scope:collect', \App\Http\Middleware\Idempotent::class])->name('api.v1.payment_requests.store');
        Route::get('/payment-requests/{id}', 'show')->middleware('api.scope:read')->name('api.v1.payment_requests.show');
        Route::post('/payment-requests/{id}/cancel', 'cancel')->middleware('api.scope:collect')->name('api.v1.payment_requests.cancel');
        Route::post('/payment-requests/{id}/settle', 'settle')->middleware(['api.scope:payout'])->name('api.money.v1.payment_requests.settle');
    });

    // Connected accounts: the platform asks people to connect, lists and disconnects them (§6)
    Route::middleware('api.scope:connect')->controller(\App\Http\Controllers\Api\V1\ConnectController::class)->group(function () {
        Route::post('/connect/links', 'link')->name('api.v1.connect.link');
        Route::get('/connect/accounts', 'index')->name('api.v1.connect.index');
        Route::post('/connect/accounts/{id}/disconnect', 'disconnect')->name('api.v1.connect.disconnect');
    });

    // Webhook endpoints (§8)
    Route::middleware('api.scope:read')->controller(\App\Http\Controllers\Api\V1\WebhooksController::class)->group(function () {
        Route::get('/webhooks', 'index')->name('api.v1.webhooks.index');
        Route::post('/webhooks', 'store')->name('api.v1.webhooks.store');
        Route::delete('/webhooks/{id}', 'destroy')->whereNumber('id')->name('api.v1.webhooks.destroy');
    });
});

/*
| Sharet mobile app API v1 (/api/mobile/v1). Device tokens, not API keys. Money routes are named api.money.* so the
| ledger freeze in SystemGuard covers them, and they need an Idempotency-Key. Docs: docs/v2/MOBILE-API.md
*/
Route::prefix('mobile/v1')->name('api.mobile.')->controller(\App\Http\Controllers\Mobile\MobileController::class)->group(function () {
    Route::get('config', 'config')->middleware('throttle:60,1,mobile-config')->name('config');
    Route::post('auth/login', 'login')->middleware('throttle:10,1,mobile-login')->name('login');

    Route::middleware([\App\Http\Middleware\AuthenticateDevice::class, 'throttle:120,1,mobile-device'])->group(function () {
        Route::post('auth/logout', 'logout')->name('logout');
        Route::get('devices', 'devices')->name('devices');
        Route::delete('devices/{id}', 'revokeDevice')->whereNumber('id')->name('devices.revoke');
        Route::get('me', 'me')->name('me');
        Route::get('activity', 'activity')->name('activity');
        Route::get('lookup', 'lookup')->name('lookup');
        Route::post('pin', 'pin')->name('pin');
        Route::get('orders/{uuid}', 'order')->name('order');
        Route::get('account-number', 'accountNumber')->name('account-number');
        Route::get('favourites', 'favourites')->name('favourites');
        // saved payees (v2.28) and in-app verification (v2.28)
        Route::get('payees', [\App\Http\Controllers\PayeeController::class, 'index'])->name('payees');
        Route::post('payees', [\App\Http\Controllers\PayeeController::class, 'store'])->middleware('throttle:30,1,mobile-payees')->name('payees.store');
        Route::patch('payees/{id}', [\App\Http\Controllers\PayeeController::class, 'update'])->whereNumber('id')->name('payees.update');
        Route::delete('payees/{id}', [\App\Http\Controllers\PayeeController::class, 'destroy'])->whereNumber('id')->name('payees.destroy');
        Route::get('payees/{id}', [\App\Http\Controllers\PayeeController::class, 'show'])->whereNumber('id')->name('payees.show');
        // scheduled payments, budgets and the Savings pot (v2.32); creating/changing auto-pay and moving savings are money routes below
        Route::get('scheduled', [\App\Http\Controllers\ScheduledController::class, 'index'])->name('scheduled');
        Route::get('scheduled/upcoming', [\App\Http\Controllers\ScheduledController::class, 'upcoming'])->name('scheduled.upcoming');
        Route::post('scheduled/{id}/{action}', [\App\Http\Controllers\ScheduledController::class, 'action'])->whereNumber('id')->where('action', 'pause|resume|skip')->name('scheduled.action');
        Route::delete('scheduled/{id}', [\App\Http\Controllers\ScheduledController::class, 'destroy'])->whereNumber('id')->name('scheduled.destroy');
        Route::get('budgets', [\App\Http\Controllers\BudgetsController::class, 'index'])->name('budgets');
        Route::get('budgets/summary', [\App\Http\Controllers\BudgetsController::class, 'summary'])->name('budgets.summary');
        Route::get('budgets/savings', [\App\Http\Controllers\BudgetsController::class, 'savings'])->name('budgets.savings');
        Route::get('budgets/recap', [\App\Http\Controllers\BudgetsController::class, 'recap'])->name('budgets.recap');
        Route::post('budgets/savings/round-ups', [\App\Http\Controllers\BudgetsController::class, 'roundUps'])->name('budgets.round-ups');
        Route::post('budgets/savings/reminders', [\App\Http\Controllers\BudgetsController::class, 'reminders'])->name('budgets.reminders');
        Route::patch('budgets/{kind}', [\App\Http\Controllers\BudgetsController::class, 'update'])->where('kind', 'fun|monthly|business|savings')->name('budgets.update');
        Route::patch('orders/{uuid}/tag', [\App\Http\Controllers\OrderTagController::class, 'update'])->name('orders.tag');
        Route::get('statements/business', [\App\Http\Controllers\StatementController::class, 'business'])->name('statements.business');
        Route::get('kyc', [\App\Http\Controllers\Mobile\KycController::class, 'show'])->name('kyc');
        Route::post('kyc/documents/{type}', [\App\Http\Controllers\Mobile\KycController::class, 'upload'])->where('type', '[a-z_]+')->middleware('throttle:30,1,mobile-kyc')->name('kyc.upload');
        Route::post('quick-pay', 'quickPay')->middleware('throttle:10,1,mobile-quick-pay')->name('quick-pay');
        Route::post('phone-lock', 'phoneLock')->middleware('throttle:10,1,mobile-phone-lock')->name('phone-lock');
        Route::post('auth/unlock', 'unlock')->middleware('throttle:10,1,mobile-unlock')->name('unlock');
        Route::post('me/freeze', 'freeze')->name('freeze');
        Route::post('me/unfreeze', 'unfreeze')->middleware('throttle:10,1,mobile-unfreeze')->name('unfreeze');
        Route::get('requests', 'requests')->name('requests');
        Route::post('requests', 'askMoney')->middleware('throttle:20,1,mobile-requests')->name('requests.ask');
        Route::post('requests/split', 'splitBill')->middleware('throttle:10,1,mobile-requests')->name('requests.split');
        Route::post('requests/{id}/{action}', 'requestAction')->where('action', 'decline|remind|cancel')->middleware('throttle:20,1,mobile-requests')->name('requests.action');
    });
});

Route::prefix('mobile/v1')->name('api.money.mobile.')->controller(\App\Http\Controllers\Mobile\MobileController::class)
    ->middleware([\App\Http\Middleware\AuthenticateDevice::class, 'throttle:30,1,mobile-money', \App\Http\Middleware\Idempotent::class])->group(function () {
        Route::post('send/sharet', 'sendSharet')->name('send-sharet');
        Route::post('quote', 'quote')->name('quote');
        Route::post('orders/{uuid}/confirm', 'confirm')->name('confirm');
        Route::post('add-money', 'addMoney')->name('add-money');
        Route::post('add-money/card', 'addByCard')->name('add-money-card');
        Route::post('requests/{id}/pay', 'payRequest')->name('requests.pay');
        Route::post('scheduled', [\App\Http\Controllers\ScheduledController::class, 'store'])->name('scheduled.store');
        Route::patch('scheduled/{id}', [\App\Http\Controllers\ScheduledController::class, 'update'])->whereNumber('id')->name('scheduled.update');
        Route::post('budgets/savings/add', [\App\Http\Controllers\BudgetsController::class, 'add'])->name('savings.add');
        Route::post('budgets/savings/withdraw', [\App\Http\Controllers\BudgetsController::class, 'withdraw'])->name('savings.withdraw');
    });

/*
| Business and Trade in the app (Phase 2; docs/v2/MOBILE-API.md § Business, § Trade). Preparing, rejecting and team
| changes move nothing; approving a batch and paying an invoice are money routes (Idempotency-Key, ledger freeze).
*/
Route::prefix('mobile/v1')->name('api.mobile.')->middleware([\App\Http\Middleware\AuthenticateDevice::class, 'throttle:120,1,mobile-device'])->group(function () {
    Route::post('feedback', \App\Http\Controllers\FeedbackController::class)->middleware('throttle:10,1,feedback')->name('feedback'); // "How was that?" after the first payment
    // My businesses (v2.29): the switcher, adding a business, and the funding screen. Moving money is below (api.money.*).
    Route::controller(\App\Http\Controllers\Mobile\BusinessesController::class)->prefix('businesses')->name('businesses.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('throttle:10,1,mobile-business-add')->name('store');
        Route::post('{business}/switch', 'switch')->where('business', '[0-9]+|personal')->middleware('throttle:30,1,mobile-business-switch')->name('switch');
        Route::get('{id}/fund', 'fund')->whereNumber('id')->name('fund');
    });
    Route::controller(\App\Http\Controllers\Mobile\BusinessController::class)->prefix('business')->name('business.')->group(function () {
        Route::get('/', 'home')->name('home');
        Route::get('batches', 'batches')->name('batches');
        Route::post('batches', 'store')->middleware('throttle:20,1,mobile-business-prepare')->name('batches.store');
        Route::get('batches/{id}', 'batch')->name('batches.show');
        Route::get('batches/{id}/report', 'report')->name('batches.report');
        Route::post('batches/{id}/repeat', 'repeat')->middleware('throttle:20,1,mobile-business-prepare')->name('batches.repeat');
        Route::post('batches/{id}/reject', 'reject')->name('batches.reject');
        Route::post('batches/{id}/cancel', 'cancel')->name('batches.cancel');
        Route::get('payees', 'payees')->name('payees');
        Route::get('team', 'team')->name('team');
        Route::post('team', 'invite')->middleware('throttle:10,1,mobile-business-team')->name('team.invite');
        Route::patch('team/{id}', 'updateMember')->whereNumber('id')->middleware('throttle:10,1,mobile-business-team')->name('team.update');
        Route::delete('team/{id}', 'removeMember')->whereNumber('id')->middleware('throttle:10,1,mobile-business-team')->name('team.remove');
        Route::get('statement', 'statement')->name('statement');
    });
    Route::controller(\App\Http\Controllers\Mobile\TradeController::class)->prefix('trade')->name('trade.')->group(function () {
        Route::get('/', 'home')->name('home');
        Route::post('orders', 'store')->middleware('throttle:20,1,mobile-trade')->name('orders.store');
        Route::get('orders/{id}', 'show')->whereNumber('id')->name('orders.show');
        Route::post('orders/{id}/invoice', 'invoice')->whereNumber('id')->name('orders.invoice');
        Route::post('orders/{id}/decline', 'decline')->whereNumber('id')->name('orders.decline');
        Route::post('orders/{id}/cancel', 'cancel')->whereNumber('id')->name('orders.cancel');
        Route::post('orders/{id}/finance', 'finance')->whereNumber('id')->name('orders.finance');
        Route::post('fx-quotes', 'quote')->middleware('throttle:30,1,mobile-trade')->name('fx-quotes.store');
        Route::get('fx-quotes/{id}', 'showQuote')->name('fx-quotes.show');
    });
});

Route::prefix('mobile/v1')->name('api.money.mobile.')->middleware([\App\Http\Middleware\AuthenticateDevice::class, 'throttle:30,1,mobile-money', \App\Http\Middleware\Idempotent::class])->group(function () {
    Route::post('businesses/{id}/fund/mpesa', [\App\Http\Controllers\Mobile\BusinessesController::class, 'mpesa'])->whereNumber('id')->name('businesses.fund.mpesa');
    Route::post('businesses/{id}/fund/move-in', [\App\Http\Controllers\Mobile\BusinessesController::class, 'moveIn'])->whereNumber('id')->name('businesses.fund.move-in');
    Route::post('businesses/{id}/fund/move-out', [\App\Http\Controllers\Mobile\BusinessesController::class, 'moveOut'])->whereNumber('id')->name('businesses.fund.move-out');
    Route::post('business/batches/{id}/approve', [\App\Http\Controllers\Mobile\BusinessController::class, 'approve'])->name('business.batches.approve');
    Route::post('trade/orders/{id}/pay', [\App\Http\Controllers\Mobile\TradeController::class, 'pay'])->whereNumber('id')->name('trade.orders.pay');
    Route::post('trade/fx-quotes/{id}/pay', [\App\Http\Controllers\Mobile\TradeController::class, 'payQuote'])->name('trade.fx-quotes.pay');
});

/*
| Phase 2 · Merchant and cashier (docs/v2/MOBILE-API.md § Merchant). The owner signs in like anyone (device token); a
| cashier's shop phone is linked to one till (till token) and opened with the cashier PIN each shift.
*/
Route::prefix('mobile/v1/merchant')->name('api.mobile.merchant.')->controller(\App\Http\Controllers\Mobile\MerchantController::class)
    ->middleware([\App\Http\Middleware\AuthenticateDevice::class, 'throttle:120,1,mobile-device'])->group(function () {
        Route::get('/', 'home')->name('home');
        Route::post('setup', 'setup')->middleware('throttle:10,1,mobile-merchant-setup')->name('setup');
        Route::get('get-paid', 'getPaid')->name('get-paid');
        Route::get('sales', 'sales')->name('sales');
        Route::get('sales/{uuid}', 'sale')->name('sale');
        Route::post('sales/{uuid}/cancel', 'cancelSale')->name('sale.cancel');
        Route::get('refunds', 'refunds')->name('refunds');
        Route::post('refunds/{uuid}/decline', 'declineRefund')->name('refunds.decline');
        Route::get('team', 'team')->name('team');
        Route::post('team', 'addCashier')->middleware('throttle:20,1,mobile-merchant-team')->name('team.add');
        Route::post('tills/{number}/{action}', 'tillAction')->whereNumber('number')->where('action', 'pause|resume|remove|code|close')->middleware('throttle:30,1,mobile-merchant-team')->name('tills.action');
        Route::get('settlement', 'settlement')->name('settlement');
        Route::post('settlement', 'saveSettlement')->middleware('throttle:10,1,mobile-merchant-settlement')->name('settlement.save');
    });

Route::prefix('mobile/v1/merchant')->name('api.money.mobile.merchant.')->controller(\App\Http\Controllers\Mobile\MerchantController::class)
    ->middleware([\App\Http\Middleware\AuthenticateDevice::class, 'throttle:30,1,mobile-money', \App\Http\Middleware\Idempotent::class])->group(function () {
        Route::post('charges', 'charge')->name('charge');
        Route::post('refunds/{uuid}/approve', 'approveRefund')->name('refunds.approve');
        Route::post('sales/{uuid}/refund', 'refundSale')->name('sale.refund');
    });

Route::prefix('mobile/v1/cashier')->name('api.mobile.cashier.')->controller(\App\Http\Controllers\Mobile\CashierController::class)->group(function () {
    Route::post('link', 'link')->middleware('throttle:10,1,mobile-cashier-link')->name('link');
    Route::middleware([\App\Http\Middleware\AuthenticateTill::class, 'throttle:120,1,mobile-till'])->group(function () {
        Route::get('me', 'me')->name('me');
        Route::post('sign-in', 'signIn')->middleware('throttle:10,1,mobile-till-pin')->name('sign-in');
        Route::post('unlink', 'unlink')->name('unlink');
    });
    Route::middleware([\App\Http\Middleware\AuthenticateTill::class.':open', 'throttle:120,1,mobile-till'])->group(function () {
        Route::post('sign-out', 'signOut')->name('sign-out');
        Route::get('today', 'today')->name('today');
        Route::get('sales/{uuid}', 'sale')->name('sale');
        Route::post('sales/{uuid}/cancel', 'cancel')->name('sale.cancel');
        Route::post('sales/{uuid}/receipt', 'receipt')->middleware('throttle:10,1,mobile-till-receipt')->name('sale.receipt');
        Route::post('sales/{uuid}/refund', 'askRefund')->middleware('throttle:10,1,mobile-till-refund')->name('sale.refund');
        Route::post('close', 'close')->name('close');
    });
});

Route::prefix('mobile/v1/cashier')->name('api.money.mobile.cashier.')->controller(\App\Http\Controllers\Mobile\CashierController::class)
    ->middleware([\App\Http\Middleware\AuthenticateTill::class.':open', 'throttle:30,1,mobile-till-money', \App\Http\Middleware\Idempotent::class])->group(function () {
        Route::post('charges', 'charge')->name('charge');
    });
