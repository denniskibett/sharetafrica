<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\DevLogin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** LOCAL ONLY (App\Support\DevLogin): 404 unless APP_ENV=local and DEV_LOGIN=true. */
class DevLoginController extends Controller
{
    public function index()
    {
        abort_unless(DevLogin::enabled(), 404);
        $users = collect(DevLogin::USERS)->map(fn ($r) => ['label' => $r[0], 'email' => $r[1], 'group' => $r[2], 'user' => User::where('email', $r[1])->first()])->groupBy('group');

        return view('dev.roles', ['groups' => $users]);
    }

    public function loginAs(Request $request, string $user)
    {
        abort_unless(DevLogin::enabled(), 404);
        $u = is_numeric($user) ? User::find($user) : User::where('email', $user)->first();
        abort_unless($u && ! $u->is_business_wallet, 404);
        $request->has('personal') && $u->forceFill(['company_id' => null])->save();   // ?personal=1: start in the personal account
        Auth::login($u);
        $request->session()->regenerate();
        $request->session()->put('auth.password_confirmed_at', time());   // fresh-password steps pass locally

        return redirect($request->query('to', '/dashboard'));
    }
}
