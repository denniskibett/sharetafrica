{{-- System › Messages: every SMS and email Sharet sent, with when it was triggered and when it reached the recipient. --}}
@extends('layouts.app')
@section('title', 'Messages')

@php
  $card = 'rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]';
  $chip = fn ($on) => 'inline-flex h-8 items-center rounded-full border px-3 text-sm '.($on ? 'border-gray-900 bg-gray-900 text-white dark:border-[#D4FF3D] dark:bg-[#D4FF3D] dark:text-gray-900' : 'border-gray-300 text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300');
  $pill = ['delivered' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300', 'failed' => 'bg-red-50 text-red-700 dark:bg-red-500/15 dark:text-red-300',
           'expired' => 'bg-red-50 text-red-700 dark:bg-red-500/15 dark:text-red-300', 'accepted' => 'bg-blue-50 text-blue-700 dark:bg-blue-500/15 dark:text-blue-300',
           'triggered' => 'bg-amber-50 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'];
  $t = fn ($d) => $d?->timezone('Africa/Nairobi')->format('j M, H:i:s');
  $q = request()->query();
  $link = fn (array $set) => route('admin.messages.index', array_filter(array_merge($q, $set, ['page' => null]), fn ($v) => $v !== null && $v !== ''));
@endphp

@section('content')
<div class="w-full space-y-6">
  <div class="flex flex-wrap items-end justify-between gap-4">
    <div>
      <h1 class="text-2xl font-semibold text-gray-900 dark:text-white">Messages</h1>
      <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Every SMS and email: when it was triggered, when the provider took it, and when it reached the recipient (the phone for SMS, the recipient's mail server for email). Checked every two minutes.</p>
    </div>
    <form method="GET" class="flex gap-2">
      @foreach (array_intersect_key($q, array_flip(['channel', 'status'])) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
      <input name="q" value="{{ $q['q'] ?? '' }}" placeholder="Phone, email or text" aria-label="Search" class="h-10 w-56 rounded-xl border border-gray-300 bg-white px-3 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white">
    </form>
  </div>

  <div class="flex flex-wrap gap-2">
    <a href="{{ $link(['channel' => null]) }}" class="{{ $chip(empty($q['channel'])) }}">All</a>
    <a href="{{ $link(['channel' => 'sms']) }}" class="{{ $chip(($q['channel'] ?? '') === 'sms') }}">SMS</a>
    <a href="{{ $link(['channel' => 'email']) }}" class="{{ $chip(($q['channel'] ?? '') === 'email') }}">Email</a>
    <span class="mx-2 border-l border-gray-200 dark:border-gray-700"></span>
    @foreach (['delivered', 'accepted', 'triggered', 'failed'] as $s)
      <a href="{{ $link(['status' => ($q['status'] ?? '') === $s ? null : $s]) }}" class="{{ $chip(($q['status'] ?? '') === $s) }}">{{ ucfirst($s) }}</a>
    @endforeach
    <span class="ml-auto text-sm text-gray-500">Last 24 h: @foreach ($totals as $x){{ strtoupper($x->channel) }} {{ $x->status }} {{ $x->n }}@if (! $loop->last) · @endif @endforeach</span>
  </div>

  <div class="{{ $card }} overflow-x-auto">
    <table class="w-full min-w-[1000px] text-sm">
      <thead><tr class="border-b border-gray-100 text-left text-xs uppercase tracking-wide text-gray-500 dark:border-gray-800">
        <th class="px-4 py-3">Triggered</th><th class="px-4 py-3">To</th><th class="px-4 py-3">Message</th><th class="px-4 py-3">Provider took it</th><th class="px-4 py-3">Delivered</th><th class="px-4 py-3">Took</th><th class="px-4 py-3">Status</th>
      </tr></thead>
      <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
        @forelse ($messages as $m)
          <tr>
            <td class="whitespace-nowrap px-4 py-3">{{ $t($m->triggered_at) }}</td>
            <td class="px-4 py-3"><span class="text-xs font-medium text-gray-500">{{ strtoupper($m->channel) }}</span> {{ $m->to }}</td>
            <td class="max-w-md px-4 py-3 text-gray-700 dark:text-gray-300">{{ $m->preview }}@if ($m->error)<span class="block text-xs text-red-600">{{ $m->error }}</span>@endif</td>
            <td class="whitespace-nowrap px-4 py-3">{{ $t($m->accepted_at) ?? '—' }}<span class="block font-mono text-xs text-gray-400">{{ $m->provider_id }}</span></td>
            <td class="whitespace-nowrap px-4 py-3">{{ $t($m->delivered_at) ?? '—' }}</td>
            <td class="whitespace-nowrap px-4 py-3">{{ ($s = $m->took()) !== null ? ($s < 60 ? $s.' s' : round($s / 60, 1).' min') : '—' }}</td>
            <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $pill[$m->status] ?? '' }}">{{ ucfirst($m->status) }}</span></td>
          </tr>
        @empty
          <tr><td colspan="7" class="px-4 py-10 text-center text-gray-500">No messages yet.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
  {{ $messages->links() }}
</div>
@endsection
