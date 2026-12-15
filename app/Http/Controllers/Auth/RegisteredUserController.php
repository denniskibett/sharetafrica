<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\SharetMail;
use App\Models\User;
use App\Support\Identity;
use App\Support\Outbox;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        Identity::clean($request);
        $request->validate(Identity::rules(phoneRequired: true) + [
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ], Identity::MESSAGES);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'phone' => $request->phone,
            'onboarding_status' => ($open = config('onboarding.open')) ? 'invited' : 'waiting_list',
            'status' => true,
        ]);
        $open && $user->forceFill(['invited_at' => now()])->save();

        // Sign-up open (config onboarding.open): straight to setup, they choose their lane and verify. Closed: the
        // waiting list until an admin invites them. The role is never taken from the form; choosing a lane sets it.
        $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('waiting_list', 'web'));
        \App\Models\WaitingListEntry::firstOrCreate(['user_id' => $user->id], [
            'intent' => 'undecided', 'source' => 'register', 'status' => $open ? 'invited' : 'pending', 'invited_at' => $open ? now() : null,
            'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);

        // Came through someone's invite link (sharet.africa/j/<@name>): remember who invited them
        if (($by = $request->session()->pull('invited_by')) && $by !== $user->id && User::whereKey($by)->exists()) {
            $user->forceFill(['referred_by' => $by, 'referred_at' => now()])->save();
        }

        \App\Support\Footprint::record($user, $request, 'register');

        $codeFirst = \App\Support\EmailCode::enabled();
        $codeFirst ? \App\Support\EmailCode::require($user) : event(new Registered($user));
        Outbox::later($user->email, $open ? SharetMail::welcome($user) : SharetMail::waitingList($user));
    
        Auth::login($user);
    
        return redirect($codeFirst ? route('verification.code') : route('dashboard', absolute: false));
    }
}
