{{-- Profile overview. Data: GET /profile/data (ProfileController@getUserData). --}}
@extends('layouts.app')
@section('title', 'Profile')

@section('content')
<div x-data="profile('{{ route('profile.data') }}')">
  <x-ui.page-header title="Profile" subtitle="Your Sharet account at a glance." />

  @include('profile.partials.summary-card')

  @php $myBusinesses = \App\Business\Businesses::memberships(auth()->user()); @endphp
  <x-ui.card class="mb-6" title="{{ $myBusinesses->isNotEmpty() ? 'Your businesses' : 'Add a business' }}"
             subtitle="{{ $myBusinesses->isNotEmpty() ? 'Each business has its own wallet, apart from your personal money. Switch between them from the menu at the top.' : 'Run a shop or a company? Add a business from this account: its own Sharet ID, wallet and payments. Your personal account stays as it is.' }}">
    <x-slot:actions>
      @if (auth()->user()->company_id)<x-ui.button variant="secondary" icon="building-storefront" href="{{ route('settings.company') }}">Business settings</x-ui.button>@endif
      <x-ui.button :variant="$myBusinesses->isNotEmpty() ? 'secondary' : 'primary'" icon="plus" href="{{ route('businesses.create') }}">Add a business</x-ui.button>
    </x-slot:actions>
    @foreach ($myBusinesses as $mb)
      <p class="py-1 text-sm">{{ $mb->company->name }} <span class="text-app-muted">· {{ ucfirst($mb->role) }}{{ $mb->company->verified_at ? ' · Verified' : ' · Not verified yet' }}</span></p>
    @endforeach
  </x-ui.card>

  <x-ui.stats :cols="4" class="mb-6">
    <x-ui.stat label="Account level" value="data.level.label" format="raw" icon="shield-check" tone="lime" />
    <x-ui.stat label="Wallet balance" value="data.wallet.balance" format="money" icon="wallet" tone="emerald" />
    <x-ui.stat label="Member since" value="data.user.joined" format="raw" icon="calendar-days" tone="sky" />
    <x-ui.stat label="Email" value="data.user.email_verified ? 'Verified' : 'Not verified'" format="raw" icon="envelope" tone="violet" />
  </x-ui.stats>

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
    @include('profile.partials.level-card')

    <div x-data="dataTable({ url: '{{ route('dashboard.activity') }}', perPage: 5 })">
      <x-ui.table title="Recent activity" :searchable="false" :columns="[
          ['key' => 'type', 'label' => 'Type', 'type' => 'pill'],
          ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
          ['key' => 'status', 'label' => 'Status', 'type' => 'pill'],
          ['key' => 'date', 'label' => 'Date', 'type' => 'muted'],
      ]">
        <x-slot:empty>No wallet activity yet.</x-slot:empty>
      </x-ui.table>
    </div>
  </div>
</div>
@endsection
