<?php

namespace App\Http\Middleware;

use App\Support\KycRules;
use Closure;
use Illuminate\Http\Request;

/**
 * Staff are verified like customers (App\Support\KycRules). After config kyc.staff_from, a staff member who is not
 * verified cannot open staff pages (routes behind a permission or role check) except the review queue, so it never stops.
 * Their own verification (Profile) stays open. Before that date the dashboard shows a reminder.
 */
class StaffVerified
{
    private const ALWAYS_OPEN = ['admin.verifications.*', 'users.show', 'users.verify', 'users.verify.*', 'profile.*', 'dashboard', 'logout'];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || ! ($state = KycRules::staffState($user))) {
            return $next($request);
        }
        view()->share('staffKyc', $state);
        $route = $request->route();
        $guarded = $route && collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && (str_starts_with($m, 'permission:') || str_starts_with($m, 'role:')));
        if ($state === 'locked' && $guarded && ! $request->routeIs(...self::ALWAYS_OPEN)) {
            $msg = 'Verify your own account first: staff pages open once your ID and selfies are approved.';

            return $request->expectsJson() ? response()->json(['message' => $msg], 403)
                : redirect()->to(route('profile.edit').'#verification')->with('status', $msg);
        }

        return $next($request);
    }
}
