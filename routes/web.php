<?php

use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Admin\EmailDesignController;
use App\Http\Controllers\Admin\PostController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SystemController;
use App\Http\Controllers\Admin\TeamController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\CompanySettingsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\TrackController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WaitingListController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Marketing site (public)
|--------------------------------------------------------------------------
*/

Route::controller(HomeController::class)->group(function () {
    // Pages
    Route::get('/', 'index')->name('home');
    Route::get('/merchants', 'merchants')->name('merchants');
    Route::get('/personal', 'personal')->name('personal');
    Route::get('/trade', 'trade')->name('trade');
    Route::get('/developers', 'developers')->name('developers');
    Route::get('/company', 'company')->name('company');
    Route::get('/contact', 'contact')->name('contact');
});

// Dashboard › Settlements: second approval for large API batches. Names under "pay." so the ledger freeze stops approvals.
Route::middleware(['auth', 'permission:developer.api_keys|merchant.accept'])->prefix('settlements')->controller(\App\Http\Controllers\SettlementApprovalsController::class)->group(function () {
    Route::get('/', 'index')->name('settlements.index');
    Route::post('/{settlement}/approve', 'approve')->middleware('password.confirm')->name('pay.settlements.approve');
    Route::post('/{settlement}/reject', 'reject')->middleware('password.confirm')->name('pay.settlements.reject');
});

// Connected accounts, the person's side (docs/v2/INTEGRATION.md §6): consent with the PIN, and disconnect any time
Route::prefix('connect/{token}')->where(['token' => '[A-Za-z0-9]{40}'])->controller(\App\Http\Controllers\ConnectConsentController::class)->group(function () {
    Route::get('/', 'show')->middleware('throttle:60,1,connect-show')->name('connect.show');
    Route::post('/approve', 'approve')->middleware(['auth', 'throttle:10,1,connect-approve'])->name('connect.approve');
    Route::post('/decline', 'decline')->middleware(['auth', 'throttle:10,1,connect-decline'])->name('connect.decline');
});
Route::middleware('auth')->controller(\App\Http\Controllers\ConnectConsentController::class)->group(function () {
    Route::get('/connected-apps', 'index')->name('connections.index');
    Route::post('/connected-apps/{connection}/disconnect', 'revoke')->name('connections.revoke');
    // Business settings › Connected apps: owners see and disconnect platforms connected to the business wallet
    Route::get('/settings/business/connections', 'business')->name('connections.business');
    Route::post('/settings/business/connections/{connection}/disconnect', 'revokeBusiness')->name('connections.business.revoke');
});

// Public API docs (the contract: docs/v2/INTEGRATION.md). Error types link to /docs/errors#type.
Route::view('/docs', 'docs.index')->name('docs');
Route::get('/docs/errors', fn () => view('docs.index'))->name('docs.errors');

// Hosted pay page for API payment requests (docs/v2/INTEGRATION.md §3). Paying moves money: names under "pay." so the
// ledger freeze stops it. Sharet wallet needs sign-in and the PIN; M-PESA works for anyone with the link.
Route::prefix('r/{token}')->where(['token' => '[A-Za-z0-9]{40}'])->controller(\App\Http\Controllers\PayRequestController::class)->group(function () {
    Route::get('/', 'show')->middleware('throttle:60,1,pay-request-show')->name('pay-request.show');
    Route::get('/status', 'status')->middleware('throttle:60,1,pay-request-status')->name('pay-request.status');
    Route::post('/sharet', 'sharet')->middleware(['auth', 'throttle:10,1,pay-request-sharet'])->name('pay.request.sharet');
    Route::post('/top-up', 'topUp')->middleware(['auth', 'throttle:5,1,pay-request-top-up'])->name('pay.request.top-up');   // signed in: M-PESA into my wallet, then on to the payee
    Route::post('/pin', 'pin')->middleware(['auth', 'throttle:10,1,pay-request-pin'])->name('pay-request.pin');   // first-time Sharet PIN, then approve
    Route::post('/mpesa', 'mpesa')->middleware('throttle:5,1,pay-request-mpesa')->name('pay.request.mpesa');
    Route::post('/sandbox', 'sandbox')->middleware('throttle:20,1,pay-request-sandbox')->name('pay-request.sandbox');
});

// The Android app (APK uploaded by the app's scripts/release-android.sh; offered on the Developers page for testing only)
Route::get('/app/android/{abi?}', [\App\Http\Controllers\AppDownloadController::class, 'android'])->name('app.android');

Route::controller(HomeController::class)->group(function () {

    // Form submissions (public — do NOT require auth); thank-you emails are sent from HomeController
    Route::middleware('throttle:10,10,site-forms')->group(function () {
        Route::post('/personal/signup', 'storePersonalSignup')->name('personal.signup');
        Route::post('/merchants/signup', 'storeMerchantSignup')->name('merchants.signup');
        Route::post('/trade/apply', 'storeTradeApplication')->name('trade.apply');
        Route::post('/developers/apply', 'storeDeveloperApplication')->name('developers.apply');
        Route::post('/contact/send', 'storeContact')->name('contact.send');
    });
});

/*
|--------------------------------------------------------------------------
| Website analytics beacon + SEO files (sitemap, llms.txt)
|--------------------------------------------------------------------------
*/

Route::post('/t', TrackController::class)->middleware('throttle:240,1,track')
    ->withoutMiddleware([\App\Http\Middleware\ApplyIntegrations::class])->name('track');
Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('sitemap');
Route::view('/privacy', 'privacy')->name('privacy');
Route::get('/llms.txt', [SeoController::class, 'llms'])->name('llms');

/*
|--------------------------------------------------------------------------
| Authenticated routes
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {

    // Dashboard shell + its JSON (stat cards, charts, recent activity)
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/feedback', \App\Http\Controllers\FeedbackController::class)->middleware('throttle:10,1,feedback')->name('feedback'); // "How was that?" after the first payment
    Route::get('/dashboard/data', [DashboardController::class, 'data'])->name('dashboard.data');
    Route::get('/dashboard/chart/{name}', [DashboardController::class, 'chart'])->name('dashboard.chart')->where('name', '[a-z]+');
    Route::get('/dashboard/activity', [DashboardController::class, 'activity'])->name('dashboard.activity');
    Route::get('/dashboard/menu', [DashboardController::class, 'menu'])->name('dashboard.menu');
    Route::get('/search', \App\Http\Controllers\SearchController::class)->middleware('throttle:120,1,search')->name('search');   // header search

    // Waiting list status page (user side)
    Route::get('/waiting-list', [WaitingListController::class, 'show'])->name('waiting_list.show');

    // Onboarding: invited people choose their lane and fill in their details
    Route::prefix('onboarding')->name('onboarding.')->controller(OnboardingController::class)->group(function () {
        Route::get('/', 'welcome')->name('welcome');
        Route::get('/choose-lane', 'chooseLane')->name('choose_lane');
        Route::post('/choose-lane', 'storeLane')->name('store_lane');

        Route::get('/merchant', 'merchant')->name('merchant');
        Route::post('/merchant', 'storeMerchant')->name('merchant.store');

        Route::get('/business', 'business')->name('business');
        Route::post('/business', 'storeBusiness')->name('business.store');

        Route::get('/developer', 'developer')->name('developer');
        Route::post('/developer', 'storeDeveloper')->name('developer.store');

        Route::get('/individual', 'individual')->name('individual');
        Route::post('/individual', 'storeIndividual')->name('individual.store');
    });

    // Profile (overview) and account settings: personal details, verification (KYC tiers), security
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::put('/profile/verification', [ProfileController::class, 'updateVerification'])->name('profile.verification');
    Route::get('/payees', [\App\Http\Controllers\PayeeController::class, 'index'])->name('payees.index');
    Route::post('/payees', [\App\Http\Controllers\PayeeController::class, 'store'])->middleware('throttle:30,1')->name('payees.store');
    Route::get('/payees/{id}', [\App\Http\Controllers\PayeeController::class, 'show'])->whereNumber('id')->name('payees.show');
    Route::patch('/payees/{id}', [\App\Http\Controllers\PayeeController::class, 'update'])->whereNumber('id')->name('payees.update');
    Route::delete('/payees/{id}', [\App\Http\Controllers\PayeeController::class, 'destroy'])->whereNumber('id')->name('payees.destroy');
    Route::post('/profile/documents/{type}', [ProfileController::class, 'uploadDocument'])->name('profile.document.upload')->where('type', '[a-z_]+');
    Route::get('/kyc-documents/{user}/{type}', [ProfileController::class, 'document'])->name('profile.document')->where('type', '[a-z_]+');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');
    Route::get('/profile/edit', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::delete('/profile/avatar', [ProfileController::class, 'deleteAvatar'])->name('profile.delete-avatar');
    Route::get('/profile/data', [ProfileController::class, 'getUserData'])->name('profile.data');

    Route::get('/wallet', [\App\Http\Controllers\WalletController::class, 'index'])->name('wallet.index');

    // My businesses (v2.29): add one from the personal account, switch between them, fund them. Money moves are named
    // "pay." so the ledger freeze stops them.
    Route::controller(\App\Http\Controllers\BusinessesController::class)->prefix('businesses')->group(function () {
        Route::get('/new', 'create')->name('businesses.create');
        Route::post('/', 'store')->middleware('throttle:10,1,businesses-add')->name('businesses.store');
        Route::post('/switch', 'switch')->middleware('throttle:30,1,businesses-switch')->name('businesses.switch');
        Route::get('/fund', 'fund')->name('businesses.fund');
        Route::post('/{company}/fund/mpesa', 'mpesa')->whereNumber('company')->middleware('throttle:5,1,businesses-mpesa')->name('pay.businesses.mpesa');
        Route::post('/{company}/fund/move-in', 'moveIn')->whereNumber('company')->middleware('throttle:10,1,businesses-move')->name('pay.businesses.move-in');
        Route::post('/{company}/fund/move-out', 'moveOut')->whereNumber('company')->middleware('throttle:10,1,businesses-move')->name('pay.businesses.move-out');
    });

    // Business settings for each tenant (merchant / business company): bank-grade business profile
    Route::get('/settings/business', [CompanySettingsController::class, 'edit'])->name('settings.company');
    Route::put('/settings/business', [CompanySettingsController::class, 'update'])->name('settings.company.update');
    Route::post('/settings/business/logo', [CompanySettingsController::class, 'logo'])->name('settings.company.logo');
    Route::post('/settings/business/documents/{type}', [CompanySettingsController::class, 'uploadDocument'])->middleware('throttle:30,1')->name('settings.company.document.upload');
    Route::get('/settings/business/documents/{type}', [CompanySettingsController::class, 'document'])->name('settings.company.document');
    // Staff two-step sign-in (App\Support\TwoFactor)
    Route::controller(\App\Http\Controllers\Auth\TwoFactorController::class)->prefix('two-factor')->name('two-factor.')->group(function () {
        Route::get('/setup', 'setup')->name('setup');
        Route::post('/setup', 'confirm')->middleware('throttle:10,1')->name('confirm');
        Route::get('/', 'challenge')->name('challenge');
        Route::post('/', 'verify')->middleware('throttle:10,1')->name('verify');
        Route::post('/send', 'send')->middleware('throttle:3,10')->name('send');
    });
    Route::post('/users/{user}/two-factor/reset', [\App\Http\Controllers\Auth\TwoFactorController::class, 'reset'])->middleware('role:super_admin')->name('users.two-factor.reset');

    // Business › Sandbox: play money through the real payment engine, in its own database (App\Sandbox\Sandbox)
    Route::controller(\App\Http\Controllers\Business\SandboxController::class)->prefix('business/sandbox')->name('business.sandbox')->group(function () {
        Route::get('/', 'index');
        Route::post('/ask', 'ask')->middleware('throttle:10,1')->name('.ask');
        Route::post('/money', 'money')->middleware('throttle:30,1,sandbox')->name('.money');
        Route::post('/pay', 'pay')->middleware('throttle:30,1,sandbox')->name('.pay');
    });

    // People lists and reports (admins and support)
    Route::middleware('permission:admin.users')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/export', [UserController::class, 'export'])->name('users.export');
        Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
        Route::get('/users/{user}/activity', [UserController::class, 'activity'])->name('users.activity');
        Route::post('/users/{user}/verification', [UserController::class, 'verify'])->name('users.verify');
        Route::post('/users/{user}/verification/claude', [UserController::class, 'readWithClaude'])->middleware('throttle:20,1,claude-read')->name('users.verify.claude');
        Route::get('/admin/verifications', [\App\Http\Controllers\Admin\VerificationsController::class, 'index'])->name('admin.verifications.index');
        Route::post('/admin/verifications/reminders', [\App\Http\Controllers\Admin\VerificationsController::class, 'reminders'])->name('admin.verifications.reminders');
        Route::post('/admin/verifications/unfreeze/{user}', [\App\Http\Controllers\Admin\VerificationsController::class, 'unfreeze'])->name('admin.verifications.unfreeze');
        Route::get('/admin/businesses', [\App\Http\Controllers\Admin\BusinessesController::class, 'index'])->name('admin.businesses.index');
        Route::post('/admin/businesses/{company}/decision', [\App\Http\Controllers\Admin\BusinessesController::class, 'decide'])->name('admin.businesses.decide');
        Route::get('/admin/businesses/{company}/documents/{type}', [\App\Http\Controllers\Admin\BusinessesController::class, 'document'])->name('admin.businesses.document');
        Route::post('/admin/businesses/{company}/sandbox', [\App\Http\Controllers\Admin\BusinessesController::class, 'sandbox'])->name('admin.businesses.sandbox');
        Route::view('/reports', 'reports.index')->name('reports.index');
    });

    // Admin: people and the waiting list
    Route::middleware('role:admin|super_admin')->group(function () {
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::put('/users/{user}/roles', [UserController::class, 'roles'])->name('users.roles');

        Route::get('/admin/waiting-list', [WaitingListController::class, 'index'])->name('admin.waiting_list');
        Route::post('/admin/waiting-list/{user}/invite', [WaitingListController::class, 'invite'])->name('admin.waiting_list.invite');
    });
});

/*
|--------------------------------------------------------------------------
| Integrations (M-Pesa, SMS, email… per company, platform defaults for admins)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'permission:integrations.manage'])
    ->prefix('integrations')->name('integrations.')->controller(IntegrationController::class)
    ->group(function () {
        $provider = implode('|', array_keys(config('integrations')));
        Route::get('/', 'index')->name('index');
        Route::put('/{provider}', 'update')->name('update')->where('provider', $provider);
        Route::patch('/{provider}/toggle', 'toggle')->name('toggle')->where('provider', $provider);
        Route::post('/{provider}/test', 'test')->name('test')->where('provider', $provider);
        Route::post('/smtp/send-test', 'sendTestEmail')->name('smtp.send-test');
        Route::post('/{provider}/send-test-sms', 'sendTestSms')->name('sms.send-test')->where('provider', 'kenyasms');
        Route::delete('/{provider}', 'destroy')->name('destroy')->where('provider', $provider);
    });

/*
|--------------------------------------------------------------------------
| API keys for the Sharet API
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'permission:developer.api_keys|merchant.accept'])
    ->prefix('api-keys')->name('api-keys.')->controller(ApiKeyController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::patch('/{id}/toggle', 'toggle')->name('toggle')->whereNumber('id');
        Route::patch('/{id}/settings', 'settings')->name('settings');
        Route::post('/{id}/rotate', 'rotate')->name('rotate')->whereNumber('id');
        Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
    });

/*
|--------------------------------------------------------------------------
| Roles & permissions (Spatie)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'permission:admin.roles'])
    ->prefix('admin/roles')->name('admin.roles.')->controller(RoleController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{role}/data', 'getRole')->name('data');
        Route::put('/{role}', 'update')->name('update');
        Route::delete('/{role}', 'destroy')->name('destroy');
    });

/*
|--------------------------------------------------------------------------
| Website analytics (reports + click heatmap)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'permission:analytics.view'])
    ->prefix('admin/analytics')->name('admin.analytics.')->controller(AnalyticsController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/series', 'series')->name('series');
        Route::get('/heatmap', 'heatmap')->name('heatmap');
        Route::get('/clicks', 'clicks')->name('clicks');
    });

/*
|--------------------------------------------------------------------------
| Email designs + enquiries inbox
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'permission:admin.system'])->controller(EmailDesignController::class)->group(function () {
    Route::get('/admin/emails', 'index')->name('admin.emails.index');
    Route::get('/admin/emails/{key}', 'show')->name('admin.emails.show')->where('key', '[a-z-]+');
});
Route::middleware(['auth', 'permission:waiting_list.invite'])
    ->get('/admin/enquiries', [EmailDesignController::class, 'messages'])->name('admin.contact.index');
Route::middleware(['auth', 'permission:waiting_list.invite'])
    ->get('/admin/enquiries/{enquiry}/pdf', [EmailDesignController::class, 'pdf'])->whereNumber('enquiry')->name('admin.contact.pdf');

/*
|--------------------------------------------------------------------------
| Security: every domain and site on the VPS (defense agent report, ops in the scharge repo)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'permission:admin.system'])
    ->get('/admin/security', [\App\Http\Controllers\Admin\SecurityController::class, 'index'])->name('admin.security.index');

/*
|--------------------------------------------------------------------------
| System (platform admins) and the public website's team and blog
|--------------------------------------------------------------------------
*/

// Administration › Scheduled jobs: cron status and "Run now" for a fixed list of commands (fresh password, logged)
Route::middleware(['auth', 'permission:admin.system'])->prefix('admin/scheduler')->controller(\App\Http\Controllers\Admin\SchedulerController::class)->group(function () {
    Route::get('/', 'index')->name('admin.scheduler.index');
    Route::post('/run', 'run')->middleware('password.confirm')->name('admin.scheduler.run');
});

// Staff › Pricing: business tariff tables (docs/v2/INTEGRATION.md §7); saving needs a recent password
// Compliance › AML checks: held payments, blocks, the watch list (decisions need a fresh password)
Route::middleware(['auth', 'permission:compliance.view'])->prefix('admin/aml')->controller(\App\Http\Controllers\Admin\AmlController::class)->group(function () {
    Route::get('/', 'index')->name('admin.aml.index');
    Route::post('/checks/{check}/approve', 'approve')->middleware('password.confirm')->name('admin.aml.approve');
    Route::post('/checks/{check}/reject', 'reject')->middleware('password.confirm')->name('admin.aml.reject');
    Route::post('/watch', 'watch')->name('admin.aml.watch');
    Route::delete('/watch/{watch}', 'unwatch')->name('admin.aml.unwatch');
});

// Revenue share: who kept what on every payment (partner charge vs Sharet's markup)
Route::middleware(['auth', 'permission:admin.system'])->get('admin/revenue', [\App\Http\Controllers\Admin\RevenueController::class, 'index'])->name('admin.revenue.index');

// System › Payment rails: the switch (two people), Cloud9 sandbox checks, and activity across rails
Route::middleware(['auth', 'permission:admin.system'])->prefix('admin/rails')->controller(\App\Http\Controllers\Admin\RailsController::class)->group(function () {
    Route::get('/', 'index')->name('admin.rails.index');
    Route::get('/activity', 'activity')->name('admin.rails.activity');
    Route::post('/changes', 'propose')->name('admin.rails.propose');
    Route::post('/changes/{change}/approve', 'approve')->middleware('password.confirm')->name('admin.rails.approve');
    Route::post('/changes/{change}/reject', 'reject')->name('admin.rails.reject');
    Route::post('/test', 'test')->middleware('throttle:20,1')->name('admin.rails.test');
    Route::post('/backup', 'backup')->middleware('password.confirm')->name('admin.rails.backup');
    Route::post('/money-in/{deposit}/place', 'place')->middleware(['password.confirm', 'throttle:30,1'])->name('admin.rails.place');
    Route::post('/fund', 'fund')->middleware(['password.confirm', 'throttle:10,1'])->name('admin.rails.fund');
});

Route::middleware(['auth', 'permission:admin.system'])->prefix('admin/pricing')->controller(\App\Http\Controllers\Admin\PricingController::class)->group(function () {
    Route::get('/', 'index')->name('admin.pricing.index');
    Route::post('/', 'store')->middleware('password.confirm')->name('admin.pricing.store');
    Route::post('/companies/{company}/group', 'group')->middleware('password.confirm')->name('admin.pricing.group');
});

Route::middleware(['auth', 'permission:admin.system'])->group(function () {
    Route::get('/admin/system', [SystemController::class, 'index'])->name('admin.system.index');
    Route::put('/admin/system', [SystemController::class, 'update'])->name('system.update');
    Route::post('/admin/system/clear-cache', [SystemController::class, 'clearCache'])->name('system.clear-cache');
    Route::post('/admin/system/maintenance', [SystemController::class, 'toggleMaintenance'])->name('system.toggle-maintenance');
    Route::post('/admin/system/lockdown', [SystemController::class, 'lockdown'])->middleware('role:super_admin')->name('system.lockdown');

    Route::prefix('admin/team')->name('admin.team.')->controller(TeamController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('/{member}', 'update')->name('update')->whereNumber('member'); // POST: carries a photo upload
        Route::delete('/{member}', 'destroy')->name('destroy')->whereNumber('member');
    });

    Route::prefix('admin/companies')->name('admin.group-companies.')->controller(\App\Http\Controllers\Admin\GroupCompanyController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('/{company}', 'update')->name('update')->whereNumber('company');
        Route::delete('/{company}', 'destroy')->name('destroy')->whereNumber('company');
    });

    Route::prefix('admin/blog')->name('admin.posts.')->controller(PostController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/new', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{post}/edit', 'edit')->name('edit')->whereNumber('post');
        Route::get('/{post}/stats', 'stats')->name('stats')->whereNumber('post');
        Route::post('/{post}', 'update')->name('update')->whereNumber('post');
        Route::delete('/{post}', 'destroy')->name('destroy')->whereNumber('post');
    });
});

Route::get('/blog', [PostController::class, 'publicIndex'])->name('blog.index');
Route::get('/companies/{slug}', [HomeController::class, 'groupCompany'])->name('companies.show')->where('slug', '[a-z0-9-]+');
Route::get('/blog/{slug}', [PostController::class, 'publicShow'])->name('blog.show')->where('slug', '[a-z0-9-]+');

/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
*/

require __DIR__ . '/auth.php';

// A person's invite link (in their SMS and receipts): remembers who invited the visitor, then opens sign-up
Route::get('/j/{handle}', function (string $handle) {
    // A short invite code (K7Q2M), or an @name
    if ($inviter = \App\Models\User::where('invite_code', strtoupper($handle))->first() ?? \App\Support\Handle::find($handle)) {
        session(['invited_by' => $inviter->id]);
    }

    return redirect()->route('register');
})->where('handle', '[A-Za-z0-9._-]{2,40}')->middleware('throttle:60,1')->name('invite');

// Every SMS and email Sharet sent: triggered, accepted by the provider, delivered (App\Support\MessageTracking)
Route::middleware(['auth', 'permission:admin.system'])->get('admin/messages', function (\Illuminate\Http\Request $request) {
    $q = \App\Models\MessageLog::query()->latest('id');
    in_array($request->query('channel'), ['sms', 'email'], true) && $q->where('channel', $request->query('channel'));
    in_array($request->query('status'), ['triggered', 'accepted', 'delivered', 'failed', 'expired'], true) && $q->where('status', $request->query('status'));
    filled($request->query('q')) && $q->where(fn ($w) => $w->where('to', 'like', '%'.$request->query('q').'%')->orWhere('preview', 'like', '%'.$request->query('q').'%'));

    return view('admin.messages.index', ['messages' => $q->paginate(50)->withQueryString(),
        'totals' => \App\Models\MessageLog::where('triggered_at', '>', now()->subDay())->selectRaw('channel, status, count(*) as n')->groupBy('channel', 'status')->get()]);
})->name('admin.messages.index');

// LOCAL ONLY: passwordless "log in as" and role switcher (App\Support\DevLogin). Never registered in production; the
// controller also 404s unless APP_ENV=local and DEV_LOGIN=true.
if (\App\Support\DevLogin::routesLoaded()) {
    Route::get('/dev/roles', [\App\Http\Controllers\DevLoginController::class, 'index'])->name('dev.roles');
    Route::get('/dev/login-as/{user}', [\App\Http\Controllers\DevLoginController::class, 'loginAs'])->name('dev.login-as');
}

// Signed "Unsubscribe" link in greeting emails (App\Support\Greeting). A mail app's one-click POST has no session: the signature is the check.
Route::get('/unsubscribe/user/{user}', [\App\Http\Controllers\EmailUnsubscribeController::class, 'show'])->whereNumber('user')->middleware(['signed', 'throttle:30,1,email-unsubscribe'])->name('email.unsubscribe');
Route::post('/unsubscribe/user/{user}', [\App\Http\Controllers\EmailUnsubscribeController::class, 'store'])->whereNumber('user')->middleware(['signed', 'throttle:10,1,email-unsubscribe-go'])
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)->name('email.unsubscribe.go');
// The 1x1 picture in a greeting email: records a view. Not throttled: many people's mail apps fetch it from one address.
Route::get('/email/seen/{send}.gif', \App\Http\Controllers\EmailSeenController::class)->whereNumber('send')->middleware('signed')->name('email.seen');
// Greetings calendar, wording, and who was sent and viewed each one
Route::middleware(['auth', 'permission:admin.system'])->prefix('admin/greetings')->name('admin.greetings.')->controller(\App\Http\Controllers\Admin\GreetingController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/sent/{greeting}', 'sends')->where('greeting', '[a-z]+-[0-9]{4}')->name('sends');
    Route::get('/{key}/edit', 'edit')->where('key', '[a-z]+')->name('edit');
    Route::get('/{key}/preview', 'preview')->where('key', '[a-z]+')->name('preview');
    Route::put('/{key}', 'update')->where('key', '[a-z]+')->name('update');
});
