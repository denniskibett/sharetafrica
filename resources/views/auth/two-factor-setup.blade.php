{{-- Staff two-step sign-in setup (App\Support\TwoFactor): scan the QR with an authenticator app, enter its code, keep the recovery codes. --}}
@extends('layouts.auth')
@section('title', 'Two-step sign-in')
@section('own-status', '1')
@section('icon')<x-heroicon-o-shield-check class="h-7 w-7" />@endsection
@section('heading', $codes ? 'Two-step sign-in is on' : 'Set up two-step sign-in')

@section('content')
@if ($codes)
  <p class="-mt-4 mb-4 text-[15px] leading-relaxed text-app-muted">Keep these recovery codes somewhere safe (a password manager, or printed). Each works once if you lose your phone. You will not see them again.</p>
  <div class="mb-6 grid grid-cols-2 gap-2 rounded-2xl bg-app-tile p-4 font-mono text-[15px] text-app-ink">
    @foreach ($codes as $c)<span>{{ $c }}</span>@endforeach
  </div>
  <a href="{{ redirect()->intended(route('dashboard'))->getTargetUrl() }}" class="flex h-12 w-full items-center justify-center rounded-full bg-gray-900 text-[15px] font-semibold text-white hover:bg-gray-800">I saved them: continue</a>
@else
  <p class="-mt-4 mb-5 text-[15px] leading-relaxed text-app-muted">Staff pages need a second step. Open an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password…), scan this code, then enter the 6 digits it shows.</p>
  <div class="mx-auto mb-3 w-[220px] rounded-2xl bg-white p-2">{!! $qr !!}</div>
  <p class="mb-5 text-center text-xs text-app-muted">Can't scan? Enter this key: <span class="select-all font-mono text-app-ink">{{ trim(chunk_split($secret, 4, ' ')) }}</span></p>
  <form method="POST" action="{{ route('two-factor.confirm') }}" class="space-y-4">
    @csrf
    <div>
      <label for="code" class="mb-1.5 block text-[13px] font-medium text-app-muted">6-digit code from the app</label>
      <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus
             class="app-num h-16 w-full rounded-2xl border-0 bg-app-tile px-4 text-center text-[28px] tracking-[0.4em] text-app-ink focus:outline-none focus:ring-2 @error('code') ring-2 ring-red-500 @else focus:ring-app-ink/70 @enderror">
      @error('code')<p class="mt-1.5 text-xs text-red-600">{{ $message }}</p>@enderror
    </div>
    <button type="submit" class="h-12 w-full rounded-full bg-gray-900 text-[15px] font-semibold text-white hover:bg-gray-800">Turn on two-step sign-in</button>
  </form>
  <form method="POST" action="{{ route('logout') }}" class="mt-2">@csrf<button type="submit" class="h-11 w-full rounded-full text-sm font-medium text-app-muted hover:text-app-ink">Log out</button></form>
@endif
@endsection
