{{-- Customer home, a personal app: the wallet (send, receive, withdraw in the money panel), a verify prompt until the
     ID and selfies are in, and the latest transactions. ?panel=send|receive|withdraw (&to=@name) opens the panel. --}}
@extends('layouts.app')
@section('title', 'Home')

@php
    $verified = in_array($user->kyc_level, ['basic', 'standard'], true);
    $business = \App\Business\Businesses::current($user)?->company;   // v2.29 switcher: null = Personal
    $first = explode(' ', trim((string) $user->name))[0] ?: 'there';
@endphp

@section('content')
<div class="flex flex-col gap-6"
     x-data="{
        wallet: @js($wallet), rows: [], stats: {}, payees: [], loading: true,
        async load() {
          @if (! $business)
          const r = await (await fetch('{{ route('pay.index') }}?per_page=10&sort=-date', { headers: { Accept: 'application/json' } })).json();
          this.rows = r.data; this.stats = r.stats; this.wallet = r.stats.wallet;
          @endif
          this.loading = false;
        },
        async loadPayees() {
          try { this.payees = ((await (await fetch('{{ route('payees.index') }}', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })).json()).data || []).slice().sort((a, b) => (b.pinned ? 1 : 0) - (a.pinned ? 1 : 0)).slice(0, 8); } catch (e) { this.payees = []; }
        },
        // the same shape the money panel's pickPayee uses
        again(p) { sharet.panel('money', p.type === 'sharet' ? { mode: 'send', to: '@' + p.destination.handle } : { mode: 'send', type: p.type, dest: p.destination }); },
        pillTone(r) { return { in: 'bg-app-in/15 text-app-in', out: 'bg-app-tile text-app-soft', pending: 'bg-app-wait/15 text-app-wait', none: 'bg-app-tile text-app-muted' }[r.flow]; },
     }"
     x-init="load(); @if (! $business) loadPayees() @endif"
     @wallet-changed.window="load()">

  <header class="flex items-center gap-3">
    <h1 class="min-w-0 flex-1 truncate text-2xl font-bold tracking-tight">Habari, {{ $first }}</h1>
    @if ($business)<span class="inline-flex items-center gap-2 rounded-full bg-app-tile px-3 py-1.5 text-sm"><span class="rounded-full bg-[#D4FF3D] px-2 py-0.5 text-[10.5px] font-semibold uppercase text-[#050507]">Business</span><span class="max-w-[10rem] truncate">{{ $business->name }}</span></span>@endif
  </header>

  {{-- Wallet and this month side by side on wide screens; stacked on phones --}}
  <div class="grid gap-5 lg:grid-cols-[1.35fr_1fr]">
    @include('dashboard.partials.wallet')
    @if ($business)
      <section class="flex flex-col gap-3 rounded-[20px] border border-app-line bg-app-panel p-5 md:p-6">
        <h2 class="text-base font-semibold">This month</h2>
        <p class="text-sm text-app-muted">You are working in <b>{{ $business->name }}</b>. Your personal payments and figures are not shown here: switch back to Personal to see them.</p>
        <a href="{{ route('businesses.fund') }}" class="mt-auto inline-flex min-h-[44px] items-center justify-center rounded-full border border-app-line px-5 text-sm font-semibold hover:bg-app-tile">Fund this business</a>
      </section>
    @else
      @include('dashboard.partials.summary')
    @endif
  </div>

  @unless ($verified)
    <a href="{{ route('profile.edit') }}#verification" class="flex items-center gap-4 rounded-2xl border border-app-accent/40 bg-app-panel p-4 hover:border-app-accent">
      <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-app-lime text-[#050507]"><x-heroicon-o-identification class="h-6 w-6" /></span>
      <span class="min-w-0 flex-1">
        <span class="block font-semibold">Verify to start transacting</span>
        <span class="block text-sm text-app-muted">Photograph your ID (front and back) and take a quick selfie. We read your details from the ID: nothing to type.</span>
      </span>
      <x-heroicon-o-chevron-right class="h-5 w-5 shrink-0 text-app-accent" />
    </a>
  @endunless

  @if ($verified)
    @php $myBusinesses = \App\Business\Businesses::memberships($user); @endphp
    <section class="rounded-2xl border border-app-line bg-app-panel p-4">
      <div class="flex flex-wrap items-center gap-4">
        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-app-tile"><x-heroicon-o-building-storefront class="h-6 w-6" /></span>
        <span class="min-w-[11rem] flex-1">
          <span class="block font-semibold">{{ $myBusinesses->isNotEmpty() ? 'Your businesses' : 'Run a business?' }}</span>
          <span class="block text-sm text-app-muted">{{ $myBusinesses->isNotEmpty() ? $myBusinesses->map(fn ($m) => $m->company->name)->implode(' · ') : 'Add it from here: its own wallet, kept apart from your personal money.' }}</span>
        </span>
        <a href="{{ route('businesses.create') }}" class="inline-flex min-h-[44px] shrink-0 items-center rounded-full bg-app-lime px-5 text-sm font-semibold text-[#050507]">Add a business</a>
      </div>
    </section>
  @endif

  @if (\App\Support\Funnel::askFeedback(auth()->user()))
    @include('dashboard.partials.feedback')
  @endif

  @unless ($business)
  {{-- Budgets and the next bill (v2.32): four rings that open Budgets, the Savings pot, and the next scheduled payment --}}
  <section x-data="{ s: null, async init() { try { this.s = await (await fetch('{{ route('budgets.summary') }}', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })).json(); } catch (e) {} } }"
           x-show="s" x-cloak class="grid gap-5 md:grid-cols-2" aria-label="Budgets and next bill">
    <a href="{{ route('budgets.page') }}" class="flex flex-col gap-3 rounded-[20px] border border-app-line bg-app-panel p-5 hover:bg-app-tile">
      <span class="flex items-center justify-between"><span class="text-base font-semibold">Budgets</span><span class="text-xs text-app-muted" x-text="s?.savings_line || 'Open Budgets ›'"></span></span>
      <span class="flex justify-around">
        <template x-for="r in (s?.rings || [])" :key="r.kind">
          <span class="flex flex-col items-center gap-1 text-xs text-app-muted">
            <svg width="48" height="48" viewBox="0 0 48 48" aria-hidden="true"><circle cx="24" cy="24" r="19" fill="none" stroke="currentColor" stroke-opacity=".15" stroke-width="6"/>
              <circle cx="24" cy="24" r="19" fill="none" stroke-width="6" stroke-linecap="round" transform="rotate(-90 24 24)" stroke-dasharray="119.4"
                      :stroke-dashoffset="119.4 - Math.min(100, r.percent || 0) * 1.194" :stroke="r.kind === 'savings' ? '#4D6B00' : (r.state === 'red' ? '#C82828' : (r.state === 'amber' ? '#D97706' : 'currentColor'))"/></svg>
            <span x-text="r.name"></span><span class="sr-only" x-text="(r.percent || 0) + '%'"></span>
          </span>
        </template>
      </span>
    </a>
    <a href="{{ route('scheduled.page') }}" class="flex items-center gap-3 rounded-[20px] border border-app-line bg-app-panel p-5 hover:bg-app-tile">
      <span class="min-w-0 flex-1"><span class="block text-xs text-app-muted">Next bill</span>
        <span class="block truncate font-semibold" x-text="s?.next_scheduled ? s.next_scheduled.text : 'Nothing scheduled. Set up a regular payment ›'"></span></span>
      <span class="shrink-0 font-semibold tabular-nums" x-show="s?.next_scheduled" x-text="'KES ' + (s?.next_scheduled?.amount || '')"></span>
    </a>
  </section>

  {{-- Pay again: saved payees, pinned first (GET /payees); until there are some, the people paid recently --}}
  <section x-show="payees.length || stats.recent?.length" x-cloak aria-labelledby="pay-again">
    <h2 id="pay-again" class="mb-3 text-base font-semibold">Pay again</h2>
    <ul class="-mx-1 flex gap-3 overflow-x-auto px-1 pb-1">
      <template x-for="p in payees" :key="'p' + p.id">
        <li class="shrink-0"><button type="button" @click="again(p)" class="flex min-h-[44px] w-[84px] flex-col items-center gap-1.5 rounded-2xl px-1 py-2 text-center hover:bg-app-tile" :aria-label="'Pay ' + p.name + ' again'">
          <span class="relative flex h-12 w-12 items-center justify-center overflow-hidden rounded-full text-sm font-bold" :style="p.logo ? 'background:#fff' : (p.colour ? `background:${p.colour};color:#fff` : '')" :class="!p.logo && !p.colour ? 'bg-app-tile' : ''">
            <img x-show="p.logo" :src="p.logo" alt="" class="h-full w-full object-contain p-1"><span x-show="!p.logo" x-text="p.initials"></span>
          </span>
          <span class="w-full truncate text-xs font-medium" x-text="p.name"></span>
        </button></li>
      </template>
      <template x-for="(p, i) in (payees.length ? [] : (stats.recent || []))" :key="'r' + i">
        <li class="shrink-0"><button type="button" @click="sharet.panel('money', p.payload)" class="flex min-h-[44px] w-[84px] flex-col items-center gap-1.5 rounded-2xl px-1 py-2 text-center hover:bg-app-tile" :aria-label="'Pay ' + p.label + ' again'">
          <span class="flex h-12 w-12 items-center justify-center rounded-full bg-app-tile">@include('pay.partials.icon', ['expr' => 'p'])</span>
          <span class="w-full truncate text-xs font-medium" x-text="p.label"></span>
        </button></li>
      </template>
    </ul>
  </section>

  @include('pay.partials.chart')

  <section class="rounded-[20px] border border-app-line bg-app-panel p-5 md:p-6" aria-labelledby="recent-payments">
    <div class="mb-3 flex items-baseline justify-between">
      <h2 id="recent-payments" class="text-base font-semibold">Recent payments</h2>
      <a href="{{ route('pay.index') }}" class="inline-flex min-h-[44px] items-center text-[13px] text-app-soft hover:text-app-accent">All activity</a>
    </div>
    <p x-show="loading" class="py-8 text-center text-sm text-app-muted">Loading…</p>
    <div x-show="!loading && !rows.length" x-cloak class="flex flex-col items-center gap-3 py-10 text-center">
      <span class="flex h-14 w-14 items-center justify-center rounded-2xl bg-app-tile text-app-accent"><x-heroicon-o-arrows-right-left class="h-6 w-6" /></span>
      <p class="font-semibold">No transactions yet</p>
      <p class="max-w-xs text-sm text-app-muted">Receive into your wallet, or send to any M-PESA number, paybill, till, bank or Sharet @name.</p>
    </div>
    {{-- wide screens: a table --}}
    <div x-show="rows.length" x-cloak class="hidden overflow-x-auto sm:block">
      <table class="w-full border-collapse text-sm">
        <thead><tr class="text-left font-mono text-[11px] uppercase tracking-[.1em] text-app-muted">
          <th scope="col" class="border-b border-app-line px-2 py-2.5 font-medium">When</th><th scope="col" class="border-b border-app-line px-2 py-2.5 font-medium">Payment</th>
          <th scope="col" class="border-b border-app-line px-2 py-2.5 font-medium">Sharet ref</th><th scope="col" class="border-b border-app-line px-2 py-2.5 font-medium">M-PESA / bank ref</th>
          <th scope="col" class="border-b border-app-line px-2 py-2.5 font-medium">Status</th><th scope="col" class="border-b border-app-line px-2 py-2.5 text-right font-medium">KES</th>
        </tr></thead>
        <tbody>
          <template x-for="r in rows" :key="r.id">
            <tr class="cursor-pointer hover:bg-app-tile" :class="r.flow === 'none' ? 'opacity-70' : ''" @click="sharet.panel('transaction', { url: r.url })">
              <td class="whitespace-nowrap border-b border-app-line px-2 py-3 text-app-muted" x-text="r.date"></td>
              <td class="border-b border-app-line px-2 py-3"><a :href="r.url" @click.stop.prevent="sharet.panel('transaction', { url: r.url })" class="font-semibold hover:underline" x-text="r.title"></a><span class="block max-w-[16rem] truncate text-xs text-app-muted" x-text="r.to"></span></td>
              <td class="app-num whitespace-nowrap border-b border-app-line px-2 py-3" x-text="r.sharet_ref || '—'"></td>
              <td class="app-num whitespace-nowrap border-b border-app-line px-2 py-3" x-text="r.network_ref || '—'"></td>
              <td class="border-b border-app-line px-2 py-3"><span class="rounded-full px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wide" :class="pillTone(r)" x-text="r.state.label"></span></td>
              <td class="whitespace-nowrap border-b border-app-line px-2 py-3 text-right font-bold tabular-nums" :class="{ 'text-app-in': r.flow === 'in', 'text-app-out': r.flow === 'out', 'text-app-wait': r.flow === 'pending', 'text-app-muted': r.flow === 'none' }" x-text="r.flow === 'none' ? r.amount : r.signed"></td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>
    {{-- phones: one card per payment --}}
    <ul x-show="rows.length" x-cloak class="space-y-2 sm:hidden">
      <template x-for="r in rows" :key="'c' + r.id">
        <li><a :href="r.url" @click.prevent="sharet.panel('transaction', { url: r.url })" class="block min-h-[44px] rounded-2xl bg-app-tile p-3" :class="r.flow === 'none' ? 'opacity-70' : ''">
          <span class="flex items-start justify-between gap-3">
            <span class="min-w-0"><span class="block truncate font-semibold" x-text="r.title"></span><span class="block text-xs text-app-muted" x-text="r.date"></span></span>
            <span class="shrink-0 text-[15px] font-bold tabular-nums" :class="{ 'text-app-in': r.flow === 'in', 'text-app-out': r.flow === 'out', 'text-app-wait': r.flow === 'pending', 'text-app-muted': r.flow === 'none' }" x-text="r.flow === 'none' ? r.amount : r.signed"></span>
          </span>
          <span class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-app-muted">
            <span class="rounded-full px-2 py-0.5 text-[10.5px] font-semibold uppercase" :class="pillTone(r)" x-text="r.state.label"></span>
            <span class="app-num" x-text="r.sharet_ref"></span><span class="app-num" x-show="r.network_ref" x-text="r.network_ref"></span>
          </span>
        </a></li>
      </template>
    </ul>
  </section>
  @else
  <section class="rounded-[20px] border border-app-line bg-app-panel p-5 text-sm text-app-muted md:p-6">
    <h2 class="mb-1 text-base font-semibold text-app-ink">Recent payments</h2>
    Payments for {{ $business->name }} are in its business pages. Switch to Personal from the account menu to see your own payments and payees.
  </section>
  @endunless

  @include('dashboard.partials.money')
</div>
@endsection
