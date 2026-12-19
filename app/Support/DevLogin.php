<?php

namespace App\Support;

/**
 * LOCAL ONLY. Passwordless "log in as" and the floating "Switch role" link, for checking every role's journey.
 * Everything here is inert unless the app runs with APP_ENV=local AND DEV_LOGIN=true; in production the routes are
 * never registered and the link is never rendered. Seeded by `php artisan dev:seed-roles` (also local-only).
 */
final class DevLogin
{
    public static function enabled(): bool
    {
        return app()->environment('local') && (bool) config('app.dev_login');
    }

    /** Where routes are registered: local, plus testing so the 404s can be proven. Never production. */
    public static function routesLoaded(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    /** label, email, group: the seeded users the switcher offers. */
    public const USERS = [
        ['Personal, verified', 'personal@sharet.test', 'Customers'],
        ['Waiting list (invited)', 'waiting@sharet.test', 'Customers'],
        ['Business owner', 'owner@sharet.test', 'Business team'],
        ['Business maker', 'maker@sharet.test', 'Business team'],
        ['Business checker', 'checker@sharet.test', 'Business team'],
        ['Business viewer', 'viewer@sharet.test', 'Business team'],
        ['Merchant shop owner', 'merchant@sharet.test', 'Merchant'],
        ['Developer (techie)', 'techie@sharet.test', 'Developer'],
        ['Staff: support', 'support@sharet.test', 'Staff'],
        ['Staff: operations', 'operations@sharet.test', 'Staff'],
        ['Staff: admin', 'admin@sharet.test', 'Staff'],
        ['Staff: super admin', 'superadmin@sharet.test', 'Staff'],
        ['Sysadmin (super admin + admin)', 'sysadmin@sharet.africa', 'Staff'],
    ];
}
