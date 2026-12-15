{{-- Staff two-step sign-in (App\Support\TwoFactor): a code from the authenticator app, a code we send (email, else SMS), or a recovery code. --}}
@extends('layouts.auth')
@section('title', 'Two-step sign-in')
@section('own-status', '1')
@section('icon')<x-heroicon-o-shield-check class="h-7 w-7" />@endsection
@section('heading', 'Enter your code')

@section('content')
<p class="-mt-4 mb-6 text-[15px] leading-relaxed text-app-muted">Open your authenticator app and enter the 6-digit code for Sharet.</p>
@if (session('status'))
  <p class="mb-5 flex gap-2 rounded-2xl bg-app-in/10 px-4 py-3 text-sm text-app-in" role="status"><x-heroicon-o-check-circle class="h-5 w-5 shrink-0" /> {{ session('status') }}</p>
@endif
<form method="POST" action="{{ route('two-factor.verify') }}" class="space-y-4">
  @csrf
  <div>
    <label for="code" class="mb-1.5 block text-[13px] font-medium text-app-muted">Code</label>
    <input id="code" name="code" type="text" autocomplete="one-time-code" maxlength="20" required autofocus
           class="app-num h-16 w-full rounded-2xl border-0 bg-app-tile px-4 text-center text-[28px] tracking-[0.3em] text-app-ink focus:outline-none focus:ring-2 @error('code') ring-2 ring-red-500 @else focus:ring-app-ink/70 @enderror">
    @error('code')<p class="mt-1.5 text-xs text-red-600">{{ $message }}</p>@enderror
    <p class="mt-1.5 text-xs text-app-muted">No phone? Use one of your recovery codes, or have a code sent to you.</p>
  </div>
  <button type="submit" class="h-12 w-full rounded-full bg-gray-900 text-[15px] font-semibold text-white hover:bg-gray-800">Continue</button>
</form>
<div class="mt-2 space-y-1">
  <form method="POST" action="{{ route('two-factor.send') }}">@csrf<button type="submit" class="h-12 w-full rounded-full text-[15px] font-semibold text-app-ink hover:bg-app-tile">Send me a code instead</button></form>
  <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit" class="h-11 w-full rounded-full text-sm font-medium text-app-muted hover:text-app-ink">Log out</button></form>
</div>
@endsection
