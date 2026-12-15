{{-- Consent for a connected account (docs/v2/INTEGRATION.md §6): who is asking, exactly what they may do, approve with
     the Sharet PIN or decline. An owner or checker of a business can choose the business wallet instead of their own; a
     payout connection for a business then waits for a second owner or checker, who approves on this same page, unless the
     person is the business's only approver (config business.connect_single_approver_when_sole_member). Icons only. --}}
@extends('layouts.auth')
@php
    $business = $c->company;
    $open = in_array($c->status, ['pending', 'awaiting_approval'], true) && ! $c->expires_at->isPast();
    $heading = match (true) {
        $c->status === 'active' => 'Connected to '.$platform,
        $c->status === 'awaiting_approval' && $business => 'Connect '.$platform.' to '.$business->name,
        default => 'Connect '.$platform.' to your Sharet account',
    };
    $choices = collect([['value' => 'personal', 'name' => 'you', 'label' => 'My personal account', 'approvals' => 1, 'sole' => false]])
        ->merge(collect($businesses ?? [])->map(fn ($b) => ['value' => $b['sharet_id'], 'name' => $b['name'], 'label' => $b['name'], 'handle' => $b['handle'], 'approvals' => $b['approvals'], 'sole' => $b['sole'] ?? false]));
@endphp
@section('title', 'Connect '.$platform)
@section('heading', $heading)
@section('lede', $c->status === 'active' ? 'You can disconnect any time in '.($business ? 'Business settings' : 'Account › Connected apps').'.' : $platform.' would like to act for '.($business ? $business->name.'\'s' : 'your').' Sharet account.')

@section('content')
<div class="space-y-5">
  @if ($errors->any())<div class="rounded-2xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $errors->first() }}</div>@endif

  @if ($c->status === 'active')
    <div class="flex items-center gap-3 rounded-2xl bg-lime-100 p-4 text-[15px] font-semibold text-lime-950" role="status">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5L19 8"/></svg>
      Done. {{ $platform }} is connected{{ $business ? ' to '.$business->name : '' }}.
    </div>
  @elseif (! $open)
    <div class="rounded-2xl bg-app-tile p-4 text-[15px] text-app-muted">This link has already been used or has expired. Ask {{ $platform }} for a new one.</div>
  @else
    <div x-data="{ acct: @js(old('account', 'personal')), choices: @js($choices->keyBy('value')) }" class="space-y-5">
      @if ($c->status === 'awaiting_approval')
        <div class="rounded-2xl bg-app-tile p-4 text-[15px]" role="status">
          Approved by {{ collect($c->approvals)->pluck('name')->join(', ', ' and ') }}.
          Needs {{ $c->approvals_needed - count((array) $c->approvals) }} more owner or checker of <b>{{ $business?->name }}</b> before {{ $platform }} can act for it.
        </div>
      @endif

      @auth
        @if ($c->status === 'pending' && $choices->count() > 1)
          <fieldset class="space-y-2">
            <legend class="mb-1.5 text-[13px] font-medium text-app-muted">Which account should {{ $platform }} act for?</legend>
            @foreach ($choices as $choice)
              <label class="flex cursor-pointer items-center gap-3 rounded-2xl bg-app-tile px-4 py-3 text-[15px] has-[:checked]:ring-2 has-[:checked]:ring-app-ink/70">
                <input type="radio" name="account_choice" value="{{ $choice['value'] }}" x-model="acct" class="h-4 w-4">
                <span class="min-w-0 flex-1">
                  <span class="block font-semibold">{{ $choice['label'] }}</span>
                  <span class="block text-xs text-app-muted">
                    @if ($choice['value'] === 'personal'){{ '@'.\App\Support\Handle::for(auth()->user()) }} · {{ auth()->user()->sharet_id }}@else Business · {{ $choice['handle'] }} · {{ $choice['value'] }}@endif
                    @if ($choice['approvals'] > 1) · needs {{ $choice['approvals'] }} people: you and an owner or checker @elseif ($choice['sole']) · You are the only approver on this business @endif
                  </span>
                </span>
              </label>
            @endforeach
          </fieldset>
          @if ($choices->contains('sole', true))
            <p x-show="choices[acct]?.sole" x-cloak class="rounded-2xl bg-app-tile p-4 text-[15px]" role="status">
              You are the only approver on this business, so your approval is enough. Once you add a checker in Team, letting an app send money will need two people.
            </p>
          @endif
        @endif
      @endauth

      @php $who = $c->status === 'awaiting_approval' ? $business?->name : null; @endphp
      <ul class="space-y-3 rounded-3xl bg-app-tile p-5 text-[15px]">
        @if (in_array('collect', $c->scopes, true))
          <li class="flex gap-3"><svg class="mt-0.5 shrink-0" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 7L7 17"/><path d="M16 17H7V8"/></svg>
            @if ($who)
              <span><b>Collect payments for {{ $who }}.</b> Money they collect lands in <b>{{ $who }}'s</b> Sharet wallet, never theirs.</span>
            @else
              <span x-show="acct === 'personal'"><b>Collect payments for you.</b> Money they collect lands in <b>your</b> Sharet wallet, never theirs.</span>
              <span x-show="acct !== 'personal'" x-cloak><b>Collect payments for <span x-text="choices[acct]?.name"></span>.</b> Money they collect lands in <b>the business's</b> Sharet wallet, never theirs.</span>
            @endif
          </li>
        @endif
        @if (in_array('payout', $c->scopes, true))
          <li class="flex gap-3"><svg class="mt-0.5 shrink-0" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17L17 7"/><path d="M8 7h9v9"/></svg>
            @if ($who)
              <span><b>Send money from {{ $who }}'s wallet</b> without asking for a PIN each time. Free to other Sharet accounts; sending to M-PESA or a bank is charged to the business.</span>
            @else
              <span x-show="acct === 'personal'"><b>Send money from your wallet</b> without asking for your PIN each time. Free to other Sharet accounts; sending to M-PESA or a bank is charged.</span>
              <span x-show="acct !== 'personal'" x-cloak><b>Send money from <span x-text="choices[acct]?.name"></span>'s wallet</b> without asking for a PIN each time. Free to other Sharet accounts; sending to M-PESA or a bank is charged to the business.</span>
            @endif
          </li>
        @endif
        <li class="flex gap-3"><svg class="mt-0.5 shrink-0" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/></svg>
          @if ($who)
            <span>An owner or checker of {{ $who }} can disconnect at any time in Business settings. The business's verification and limits still apply.</span>
          @else
            <span x-show="acct === 'personal'">You can disconnect at any time in Account › Connected apps. Your limits and our checks still apply.</span>
            <span x-show="acct !== 'personal'" x-cloak>An owner or checker can disconnect at any time in Business settings. The business's verification and limits still apply.</span>
          @endif
        </li>
      </ul>

      @auth
        @if ($c->status === 'pending' || $canApproveNext)
          <form method="POST" action="{{ route('connect.approve', $c->token) }}" class="space-y-3">
            @csrf
            @if ($c->status === 'pending')<input type="hidden" name="account" :value="acct" value="personal">@endif
            <x-ui.form-input label="Your Sharet PIN" name="pin" type="password" inputmode="numeric" autocomplete="off" maxlength="8" required />
            <button type="submit" class="h-12 w-full rounded-full bg-gray-900 text-[15px] font-semibold text-white hover:bg-gray-800">Allow {{ $platform }}</button>
          </form>
          <form method="POST" action="{{ route('connect.decline', $c->token) }}">
            @csrf
            <button type="submit" class="h-12 w-full rounded-full bg-app-tile text-[15px] font-semibold hover:bg-app-raised">No thanks</button>
          </form>
          @if ($c->status === 'pending')
            <p class="text-xs text-app-muted" x-show="acct === 'personal'">Connecting {{ '@'.\App\Support\Handle::for(auth()->user()) }} · {{ auth()->user()->sharet_id }}</p>
            <p class="text-xs text-app-muted" x-show="acct !== 'personal'" x-cloak>Connecting <span x-text="choices[acct]?.handle"></span> · <span x-text="acct"></span></p>
          @else
            <p class="text-xs text-app-muted">Approving for {{ $business?->name }} · {{ $business?->sharet_id }}</p>
          @endif
        @else
          <p class="text-sm text-app-muted">Send this page to another owner or checker of {{ $business?->name }}. They sign in and approve it with their own PIN.</p>
        @endif
      @else
        <a href="{{ route('login') }}" class="flex h-12 w-full items-center justify-center rounded-full bg-gray-900 text-[15px] font-semibold text-white hover:bg-gray-800">Sign in to continue</a>
        <p class="text-center text-sm text-app-muted">New to Sharet? <a href="{{ route('register') }}" class="font-semibold text-app-ink underline-offset-4 hover:underline">Create an account</a></p>
      @endauth
    </div>
  @endif
</div>
@endsection
