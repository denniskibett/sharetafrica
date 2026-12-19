<?php

namespace App\Http\Middleware;

use App\Support\KycRules;
use App\Support\TwoFactor;
use Closure;
use Illuminate\Http\Request;

/**
 * Every staff account (support, operations, techie, admin, super admin) signs in to staff pages in two steps
 * (App\Support\TwoFactor). Staff pages are routes behind a permission or role check; their own customer pages stay
 * as they are. No two-step sign-in yet: set it up first. Set up: enter a code once per sign-in.
 */
class StaffTwoFactor
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $route = $request->route();
        if (! config('security.staff_two_factor') || ! $user || ! KycRules::isStaff($user) || $request->routeIs('two-factor.*', 'logout')) {
            return $next($request);
        }
        $guarded = $route && collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && (str_starts_with($m, 'permission:') || str_starts_with($m, 'role:')));
        if (! $guarded || $request->session()->get(TwoFactor::SESSION)) {
            return $next($request);
        }
        $to = TwoFactor::enabled($user) ? route('two-factor.challenge') : route('two-factor.setup');
        $msg = TwoFactor::enabled($user) ? 'Enter the code from your authenticator app to open staff pages.' : 'Set up two-step sign-in to open staff pages.';
        if ($request->expectsJson()) {   // a list or chart loading in the background: say why and where, never become the page to return to
            return response()->json(['message' => $msg, 'code' => 'two_factor', 'redirect' => $to], 403);
        }
        $request->isMethod('GET') && $request->session()->put('url.intended', $request->fullUrl());

        return redirect()->to($to);
    }
}
