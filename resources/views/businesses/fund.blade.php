{{-- Fund a business (v2.29): M-PESA into its wallet, its paybill number, and moves to and from the personal wallet. --}}
@extends('layouts.app')
@section('title', 'Fund '.$company->name)

@section('content')
@php $card = 'rounded-2xl border border-app-line bg-app-panel p-5'; @endphp
<div class="mx-auto flex max-w-2xl flex-col gap-5 py-2 md:py-8">
  <div>
    <p class="text-[13px] font-medium text-app-muted"><span class="rounded-full bg-app-tile px-2 py-0.5 text-xs font-semibold">Business</span> {{ ucfirst($member->role) }}</p>
    <h1 class="mt-1">{{ $company->name }}</h1>
    <p class="mt-1 text-[15px] text-app-muted">Business wallet <b class="text-app-ink">KES {{ $balance }}</b> · your personal wallet KES {{ $personal }} · {{ '@'.$handle }}</p>
  </div>

  @if (session('success'))<p class="rounded-2xl bg-app-in/10 px-4 py-3 text-sm text-app-in" role="status">{{ session('success') }}</p>@endif
  @if ($errors->any())<p class="rounded-2xl bg-red-500/10 px-4 py-3 text-sm text-red-600" role="alert">{{ $errors->first() }}</p>@endif

  @unless ($verified)
    <div class="{{ $card }}"><p class="font-semibold">This business is not verified yet</p>
      <p class="mt-1 text-sm text-app-muted">Its wallet opens for money once Sharet has checked its details and documents.</p>
      <a href="{{ route('settings.company') }}" class="mt-3 inline-flex h-11 items-center rounded-full bg-app-lime px-6 text-sm font-semibold text-[#050507]">Open Business settings</a></div>
  @elseif (! $canFund)
    <div class="{{ $card }}"><p class="text-sm text-app-muted">Your role ({{ $member->role }}) can see this business but not put money into it.</p></div>
  @else
    <section class="{{ $card }}">
      <h2 class="text-base font-semibold">Add money from M-PESA</h2>
      <p class="mt-1 text-sm text-app-muted">We send an M-PESA prompt to your phone and the money goes straight into the business wallet. A business pays the payment charge on money in, taken out of what arrives.</p>
      <form method="POST" action="{{ route('pay.businesses.mpesa', $company->id) }}" class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-end">
        @csrf
        <x-ui.form-input class="flex-1" label="Amount (KES)" name="amount" inputmode="numeric" required placeholder="5,000" />
        <button type="submit" class="h-12 rounded-full bg-app-lime px-8 text-[15px] font-semibold text-[#050507]">Send prompt</button>
      </form>
      @if ($account)
        <div class="mt-4 rounded-xl bg-app-tile p-4 text-sm">
          <p class="font-medium">Or pay the business's own paybill number from the M-PESA menu or your bank</p>
          <p class="mt-1 text-app-muted">Paybill <b class="text-app-ink">{{ $account['paybill'] }}</b> · Account <b class="text-app-ink">{{ $account['formatted'] }}</b></p>
        </div>
      @endif
    </section>

    <section class="{{ $card }}">
      <h2 class="text-base font-semibold">Move from my personal wallet</h2>
      <p class="mt-1 text-sm text-app-muted">Free and instant. Needs your Sharet PIN.</p>
      <form method="POST" action="{{ route('pay.businesses.move-in', $company->id) }}" class="mt-3 grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
        @csrf <input type="hidden" name="ref" value="{{ $ref }}">
        <x-ui.form-input label="Amount (KES)" name="amount" inputmode="numeric" required />
        <x-ui.form-input label="Sharet PIN" name="pin" type="password" inputmode="numeric" autocomplete="off" required />
        <button type="submit" class="h-12 rounded-full bg-app-ink px-8 text-[15px] font-semibold text-app-bg">Move</button>
      </form>
    </section>

    @if ($owner)
      <section class="{{ $card }}">
        <h2 class="text-base font-semibold">Move to my personal wallet</h2>
        <p class="mt-1 text-sm text-app-muted">Owners only. Free and instant, inside your approval limit; very large amounts need two approvers and go through Business payments.</p>
        <form method="POST" action="{{ route('pay.businesses.move-out', $company->id) }}" class="mt-3 grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
          @csrf <input type="hidden" name="ref" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
          <x-ui.form-input label="Amount (KES)" name="amount" inputmode="numeric" required />
          <x-ui.form-input label="Sharet PIN" name="pin" type="password" inputmode="numeric" autocomplete="off" required />
          <button type="submit" class="h-12 rounded-full bg-app-ink px-8 text-[15px] font-semibold text-app-bg">Move</button>
        </form>
      </section>
    @endif
  @endunless
</div>
@endsection
