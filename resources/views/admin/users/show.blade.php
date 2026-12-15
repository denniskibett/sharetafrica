{{-- One person. Data: UserController@show as JSON; wallet activity from users.activity. --}}
@extends('layouts.app')
@section('title', $user->name)

@section('content')
<div x-data="{ d: { person: {}, level: { basic: {}, standard: {} }, stats: {}, details: [], documents: [], timeline: [], roles: [], all_roles: [] }, loading: true,
               async load() { this.d = await (await fetch('{{ route('users.show', $user) }}', { headers: { Accept: 'application/json' } })).json(); this.loading = false } }"
     x-init="load()">
  <x-ui.page-header title="Person" subtitle="Account, verification and activity.">
    <x-ui.button variant="secondary" icon="arrow-left" href="{{ route('users.index') }}">All people</x-ui.button>
  </x-ui.page-header>

  @include('admin.users.partials.summary')

  @if (\App\Support\KycRules::isStaff($user) && auth()->user()->hasRole('super_admin'))
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-gray-200 bg-white px-5 py-4 text-sm dark:border-gray-800 dark:bg-white/[0.03]">
      <p class="text-gray-700 dark:text-gray-300">Two-step sign-in: <strong>{{ \App\Support\TwoFactor::enabled($user) ? 'on' : 'not set up yet' }}</strong>@if (session('status')) · {{ session('status') }}@endif</p>
      @if (\App\Support\TwoFactor::enabled($user) && ! $user->is(auth()->user()))
        <form method="POST" action="{{ route('users.two-factor.reset', $user) }}" onsubmit="return confirm('Reset {{ e($user->name) }}\'s two-step sign-in? They set it up again at their next staff sign-in.')">
          @csrf<x-ui.button type="submit" variant="secondary" icon="arrow-path">Reset (lost phone)</x-ui.button>
        </form>
      @endif
    </div>
  @endif

  <x-ui.stats :cols="4" class="mb-6">
    <x-ui.stat label="Account level" value="d.level.label" format="raw" icon="shield-check" tone="lime" />
    <x-ui.stat label="Wallet balance" value="d.stats.balance" format="money" icon="wallet" tone="emerald" />
    <x-ui.stat label="Transactions" value="d.stats.transactions" icon="arrows-right-left" tone="sky" />
    <x-ui.stat label="API keys" value="d.stats.keys" icon="key" tone="violet" />
  </x-ui.stats>

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.6fr)]">
    <div class="space-y-6">
      @include('admin.users.partials.details')
      @include('admin.users.partials.timeline')
      @include('admin.users.partials.footprint')
    </div>
    <div class="space-y-6">
      @include('admin.users.partials.review')
      @include('admin.users.partials.documents')
      <div x-data="dataTable({ url: '{{ route('users.activity', $user) }}', perPage: 5 })">
        <x-ui.table title="Wallet activity" :searchable="false" :columns="[
            ['key' => 'type', 'label' => 'Type', 'type' => 'pill'],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money', 'sort' => 'amount'],
            ['key' => 'status', 'label' => 'Status', 'type' => 'pill'],
            ['key' => 'date', 'label' => 'Date', 'type' => 'muted', 'sort' => 'date'],
        ]">
          <x-slot:empty>No wallet activity yet.</x-slot:empty>
        </x-ui.table>
      </div>
    </div>
  </div>

  @include('admin.users.partials.roles')
</div>
@endsection
