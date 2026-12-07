{{-- Business › Sandbox: play money through the real payment engine, in its own database. Nothing here is real money or reaches anyone. --}}
@extends('layouts.app')
@section('title', 'Sandbox')

@php
  $card = 'rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]';
  $input = 'ui-input h-12 w-full rounded-2xl border-0 bg-gray-100 px-4 text-[15px] text-gray-800 focus:outline-none focus:ring-2 focus:ring-gray-900/70 dark:bg-white/[0.06] dark:text-white/90';
  $tone = ['green' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300', 'red' => 'bg-red-50 text-red-700 dark:bg-red-500/15 dark:text-red-300',
           'amber' => 'bg-amber-50 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'];
@endphp

@section('content')
<div class="w-full space-y-6">
  <div>
    <h1 class="text-2xl font-semibold text-gray-900 dark:text-white">Sandbox <span class="ml-2 rounded-full bg-amber-100 px-2 py-0.5 align-middle text-xs font-medium text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">Play money</span></h1>
    <p class="mt-1 max-w-3xl text-sm text-gray-500 dark:text-gray-400">Try {{ $company->name }}'s payments before going live: the same payment engine, ledger and fees as live, in a separate copy with play money. Nothing here is real, and nobody gets an SMS or email.</p>
  </div>

  @if ($status !== 'approved')
    <div class="{{ $card }} max-w-2xl space-y-3" x-data="{ busy: false, async ask() { this.busy = true; try { await window.sharet.send('POST', '{{ route('business.sandbox.ask') }}'); window.location.reload(); } catch (e) {} finally { this.busy = false; } } }">
      @if ($status === 'requested')
        <p class="font-medium text-gray-900 dark:text-white">Waiting for Sharet</p>
        <p class="text-sm text-gray-600 dark:text-gray-400">You asked for a sandbox. Our team opens it after a quick look, usually within a working day.</p>
      @else
        @if ($status === 'revoked')<p class="text-sm text-red-600">Your sandbox was closed{{ filled($state['reason'] ?? null) ? ': '.$state['reason'] : '' }}.</p>@endif
        <p class="font-medium text-gray-900 dark:text-white">Open a sandbox</p>
        @if ($missing)
          <p class="text-sm text-gray-600 dark:text-gray-400">A sandbox opens for verified businesses. Still needed:</p>
          <ul class="list-disc space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-300">@foreach ($missing as $m)<li>{{ $m }}</li>@endforeach</ul>
          <a href="{{ route('settings.company') }}" class="inline-block text-sm font-medium text-gray-900 underline dark:text-white">Go to Business settings</a>
        @else
          <p class="text-sm text-gray-600 dark:text-gray-400">Your business details are complete. Ask, and our team opens it.</p>
          <x-ui.button icon="beaker" x-bind:disabled="busy" @click="ask()">Ask for a sandbox</x-ui.button>
        @endif
      @endif
    </div>
  @else
    <div class="grid gap-6 lg:grid-cols-3">
      <div class="{{ $card }}">
        <p class="text-sm text-gray-500">Sandbox balance</p>
        <p class="mt-1 text-3xl font-semibold text-gray-900 dark:text-white">KES {{ $data['balance'] }}</p>
        <p class="mt-1 text-xs text-gray-500">{{ '@'.$data['handle'] }} · play money</p>
        <form class="mt-4 space-y-3" x-data="{ form: { amount: 10000, phone: '' }, errors: {}, busy: false }"
              @submit.prevent="busy = true; errors = {}; window.sharet.send('POST', '{{ route('business.sandbox.money') }}', form).then(() => window.Turbo ? Turbo.visit(location.href, { action: 'replace' }) : location.reload()).catch(e => errors = Object.fromEntries(Object.entries(e.errors || {}).map(([k, v]) => [k, v[0]]))).finally(() => busy = false)">
          <x-ui.field label="Add play money (KES)" name="amount" type="number" min="10" max="{{ \App\Http\Controllers\Business\SandboxController::MAX_PLAY_MONEY }}" />
          <x-ui.field label="Paid from (optional)" name="phone" placeholder="0712 000 001" help="Ends in 0000: the payment fails. 9999: it answers late." />
          <x-ui.button type="submit" icon="plus" x-bind:disabled="busy">Add play money</x-ui.button>
        </form>
      </div>

      <div class="{{ $card }} lg:col-span-2">
        <p class="font-medium text-gray-900 dark:text-white">Make a test payment</p>
        <p class="mt-1 text-xs text-gray-500">Live fees apply, so you see exactly what a payment costs. Test @names: @foreach ($tests as [$h, $n]){{ '@'.$h }}@if (! $loop->last), @endif @endforeach.</p>
        <form class="mt-4 grid gap-3 sm:grid-cols-2" x-data="{ form: { type: 'phone', amount: 1000, phone: '', paybill: '', till: '', account: '', bank: '', handle: 'test.supplier', note: '' }, errors: {}, busy: false }"
              @submit.prevent="busy = true; errors = {}; window.sharet.send('POST', '{{ route('business.sandbox.pay') }}', form).then(() => window.Turbo ? Turbo.visit(location.href, { action: 'replace' }) : location.reload()).catch(e => errors = Object.fromEntries(Object.entries(e.errors || {}).map(([k, v]) => [k, v[0]]))).finally(() => busy = false)">
          <x-ui.field label="Pay to" name="type">
            <select id="f-type" x-model="form.type" class="{{ $input }}">
              <option value="phone">M-PESA number (B2C)</option><option value="paybill">Paybill (B2B)</option><option value="till">Till (B2B)</option>
              <option value="bank">Bank account</option><option value="sharet">Sharet @name</option>
            </select>
          </x-ui.field>
          <x-ui.field label="Amount (KES)" name="amount" type="number" min="10" />
          <template x-if="form.type === 'phone'"><x-ui.field label="M-PESA number" name="phone" placeholder="0712 345 678" /></template>
          <template x-if="form.type === 'paybill'"><x-ui.field label="Paybill" name="paybill" placeholder="247247" /></template>
          <template x-if="form.type === 'till'"><x-ui.field label="Till" name="till" placeholder="123456" /></template>
          <template x-if="form.type === 'bank'">
            <x-ui.field label="Bank" name="bank">
              <select id="f-bank" x-model="form.bank" class="{{ $input }}"><option value="">Choose a bank</option>@foreach ($banks as $code => $bank)<option value="{{ $code }}">{{ is_array($bank) ? ($bank['name'] ?? $code) : $bank }}</option>@endforeach</select>
            </x-ui.field>
          </template>
          <template x-if="form.type === 'paybill' || form.type === 'bank'"><x-ui.field label="Account number" name="account" /></template>
          <template x-if="form.type === 'sharet'"><x-ui.field label="@name" name="handle" /></template>
          <x-ui.field label="Note (optional)" name="note" />
          <div class="sm:col-span-2"><x-ui.button type="submit" icon="paper-airplane" x-bind:disabled="busy">Pay with play money</x-ui.button></div>
        </form>
      </div>
    </div>

    <div class="{{ $card }} overflow-x-auto">
      <p class="mb-3 font-medium text-gray-900 dark:text-white">Sandbox payments</p>
      <table class="w-full min-w-[720px] text-sm">
        <thead><tr class="border-b border-gray-100 text-left text-xs uppercase tracking-wide text-gray-500 dark:border-gray-800">
          <th class="py-2 pr-4">When</th><th class="py-2 pr-4">Payment</th><th class="py-2 pr-4">Reference</th><th class="py-2 pr-4 text-right">Amount</th><th class="py-2 pr-4 text-right">Fee</th><th class="py-2">Status</th>
        </tr></thead>
        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
          @forelse ($data['orders'] as $o)
            <tr>
              <td class="whitespace-nowrap py-2 pr-4">{{ $o['at'] }}</td>
              <td class="py-2 pr-4">{{ $o['top_up'] ? 'Play money in' : $o['to'] }}@if ($o['failure'])<span class="block text-xs text-red-600">{{ $o['failure'] }}</span>@endif</td>
              <td class="whitespace-nowrap py-2 pr-4 font-mono text-xs">{{ $o['ref'] }}</td>
              <td class="whitespace-nowrap py-2 pr-4 text-right">{{ $o['signed'] }}</td>
              <td class="whitespace-nowrap py-2 pr-4 text-right">{{ $o['in'] ? '—' : $o['charges'] }}</td>
              <td class="py-2"><span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $tone[$o['state']['tone']] ?? 'bg-gray-100 text-gray-700' }}">{{ $o['state']['label'] }}</span></td>
            </tr>
          @empty
            <tr><td colspan="6" class="py-8 text-center text-gray-500">No payments yet. Add play money, then make one.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>

    <div class="{{ $card }} overflow-x-auto">
      <p class="mb-1 font-medium text-gray-900 dark:text-white">Ledger lines on your sandbox wallet</p>
      <p class="mb-3 text-xs text-gray-500">The same double-entry postings live payments make.</p>
      <table class="w-full min-w-[600px] text-sm">
        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
          @forelse ($data['lines'] as $l)
            <tr><td class="whitespace-nowrap py-2 pr-4">{{ $l['at'] }}</td><td class="py-2 pr-4 text-gray-500">{{ $l['type'] }}</td><td class="py-2 pr-4">{{ $l['memo'] }}</td><td class="whitespace-nowrap py-2 text-right font-mono">{{ $l['amount'] }}</td></tr>
          @empty
            <tr><td class="py-6 text-center text-gray-500">Nothing yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  @endif
</div>
@endsection
