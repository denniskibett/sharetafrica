{{-- Website analytics report. Data: AnalyticsController@index (own database, no third party). --}}
@extends('layouts.app')
@section('title', 'Website analytics')

@section('content')
@php
    $card = 'rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]';
    $kpis = [
        ['Visitors', number_format($kpi['visitors']), 'Counted per day, no cookies', 'users', 'bg-violet-100 text-violet-600 dark:bg-violet-500/15 dark:text-violet-300'],
        ['Page views', number_format($kpi['views']), $kpi['per_visitor'].' per visitor', 'eye', 'bg-sky-100 text-sky-600 dark:bg-sky-500/15 dark:text-sky-300'],
        ['Time on page', $kpi['avg_time'], 'Average, 1s–30m', 'clock', 'bg-emerald-100 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300'],
        ['Bounce rate', $kpi['bounce'].'%', 'Left after one page', 'arrow-uturn-left', 'bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-300'],
        ['Scroll depth', $kpi['scroll'].'%', 'How far down people read', 'arrows-up-down', 'bg-rose-100 text-rose-600 dark:bg-rose-500/15 dark:text-rose-300'],
    ];
    $tables = [
        ['Where visitors come from', $referrers, 'Direct visits and search apps that hide the referrer are not listed.'],
        ['Campaigns (utm_campaign)', $campaigns, 'Add ?utm_source=…&utm_campaign=… to links you share to see them here.'],
        ['Devices', $devices, 'No visits yet.'],
        ['Browsers', $browsers, 'No visits yet.'],
        ['Countries', $countries, 'Shown when the site runs behind Cloudflare (CF-IPCountry).'],
    ];
@endphp

<div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
  <div>
    <h1 class="text-2xl font-semibold text-gray-900 dark:text-white">Website analytics</h1>
    <p class="mt-1 max-w-2xl text-sm text-gray-500 dark:text-gray-400">What sharet.africa visitors read and click. Stored in our own database: no cookies, no IP addresses, no third parties. Visitors who ask not to be tracked are skipped.</p>
      @include('partials.figures-as-of', ['at' => $at])
  </div>
  <div class="flex flex-wrap gap-2">
    <a href="{{ route('admin.analytics.heatmap', ['days' => $days]) }}" class="inline-flex h-10 items-center gap-2 rounded-lg border border-gray-300 px-4 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
      <x-heroicon-o-fire class="h-5 w-5 text-orange-500" /> Click heatmap
    </a>
    <div class="flex rounded-lg border border-gray-200 bg-white p-1 dark:border-gray-800 dark:bg-white/[0.03]">
      @foreach ($ranges as $value => $label)
        <a href="?days={{ $value }}" @class(['rounded-md px-3 py-1.5 text-sm font-medium', 'bg-gray-900 text-white dark:bg-white dark:text-gray-900' => $days === $value, 'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' => $days !== $value])>{{ str_replace('Last ', '', $label) }}</a>
      @endforeach
    </div>
  </div>
</div>

<div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
  @foreach ($kpis as [$label, $value, $hint, $icon, $tone])
    <div class="{{ $card }}">
      <div class="flex items-center gap-3">
        <span class="flex h-10 w-10 items-center justify-center rounded-xl {{ $tone }}"><x-dynamic-component :component="'heroicon-o-'.$icon" class="h-5 w-5" /></span>
        <span class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</span>
      </div>
      <p class="stat-num mt-4">{{ $value }}</p>
      <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $hint }}</p>
    </div>
  @endforeach
</div>

{{-- Onboarding funnel (App\Support\Funnel): people who signed up in this range, website and app together, staff left out --}}
<div class="mb-6 grid gap-6 xl:grid-cols-3">
  <section class="{{ $card }} xl:col-span-2" aria-labelledby="funnel-h">
    <div class="mb-4 flex flex-wrap items-end justify-between gap-2">
      <div>
        <h2 id="funnel-h" class="font-semibold text-gray-900 dark:text-white">Sign-up to first payment</h2>
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ number_format($funnel['signups']) }} people signed up in this range. Each bar: how many reached that step.</p>
      </div>
      @if ($funnel['biggest_drop'])
        <span class="sh-pill rounded-full bg-amber-100 px-3 py-1 text-[11px] uppercase text-amber-800">Biggest drop: {{ $funnel['biggest_drop']['label'] }} · {{ $funnel['biggest_drop']['of_previous'] }}% carry on</span>
      @endif
    </div>
    @if ($funnel['signups'])
      <ol class="flex flex-col gap-3">
        @foreach ($funnel['steps'] as $s)
          @if ($s['side'] && ! ($sideShown ?? false))
            @php $sideShown = true; @endphp
            <li class="mt-2 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Side steps</li>
          @endif
          <li class="grid grid-cols-[minmax(0,9rem)_1fr_auto] items-center gap-3 text-sm sm:grid-cols-[11rem_1fr_13rem]">
            <span class="min-w-0"><span class="block truncate font-medium text-gray-900 dark:text-white">{{ $s['label'] }}</span><span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $s['hint'] }}</span></span>
            <span class="relative h-8 overflow-hidden rounded-lg bg-gray-100 dark:bg-white/5" role="img" aria-label="{{ $s['of_signups'] }}% of sign-ups">
              <span class="absolute inset-y-0 left-0 rounded-lg {{ $s['side'] ? 'bg-[#2F6BFF]/70' : 'bg-[#D4FF3D]' }}" style="width: {{ max($s['of_signups'], $s['people'] ? 2 : 0) }}%"></span>
              <span class="tabular-nums absolute inset-y-0 left-3 flex items-center text-[13px] text-[#0A0A0C]">{{ number_format($s['people']) }}</span>
            </span>
            <span class="tabular-nums text-right text-xs text-gray-500 dark:text-gray-400">
              {{ $s['of_signups'] }}% of sign-ups
              @if ($s['of_previous'] !== null && $s['step'] !== 'signed_up')<span class="block">{{ $s['of_previous'] }}% of the step before{{ $s['median'] ? ' · '.$s['median'] : '' }}</span>
              @elseif ($s['side'])<span class="block">Optional, any order{{ $s['median'] ? ' · '.$s['median'] : '' }}</span>@endif
            </span>
          </li>
        @endforeach
      </ol>
      <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">Times are the median from sign-up. The path counts someone at a step once they reach it or any later one. Side steps (blue) are optional and taken in any order, so they show a share of sign-ups only. Accounts from before 23 Nov 2026 were filled in from their records, so their times are left out.</p>
    @else
      <p class="py-8 text-center text-sm text-gray-500 dark:text-gray-400">No sign-ups in this range yet.</p>
    @endif
  </section>

  <section class="{{ $card }}" aria-labelledby="rating-h">
    <h2 id="rating-h" class="font-semibold text-gray-900 dark:text-white">How was the first payment?</h2>
    <p class="text-sm text-gray-500 dark:text-gray-400">Asked once, after a person's first payment out (1 hard, 5 easy).</p>
    @if ($ratings['scored'])
      <p class="mt-4 flex items-baseline gap-2"><span class="stat-num">{{ $ratings['average'] }}</span><span class="text-sm text-gray-500">/ 5 from {{ $ratings['scored'] }} {{ \Illuminate\Support\Str::plural('person', $ratings['scored']) }}</span></p>
      <div class="mt-3 flex flex-col gap-1.5">
        @foreach (array_reverse($ratings['spread'], true) as $n => $count)
          <div class="flex items-center gap-2 text-xs"><span class="tabular-nums w-3">{{ $n }}</span>
            <span class="h-2 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-white/5"><span class="block h-full rounded-full bg-[#0A0A0C] dark:bg-white" style="width: {{ $ratings['scored'] ? round($count / $ratings['scored'] * 100) : 0 }}%"></span></span>
            <span class="tabular-nums w-6 text-right text-gray-500">{{ $count }}</span></div>
        @endforeach
      </div>
    @else
      <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">No ratings yet{{ $ratings['answers'] ? ' ('.$ratings['answers'].' said "Not now")' : '' }}.</p>
    @endif
    @if ($ratings['notes']->isNotEmpty())
      <h3 class="mb-2 mt-5 text-sm font-semibold text-gray-900 dark:text-white">What people wrote</h3>
      <ul class="flex flex-col gap-2 text-sm">
        @foreach ($ratings['notes'] as $note)
          <li class="rounded-xl bg-gray-50 p-3 dark:bg-white/5"><span class="sh-pill text-[11px] text-gray-500">{{ $note->score ? $note->score.'/5' : 'No score' }} · {{ \Illuminate\Support\Carbon::parse($note->updated_at)->format('j M') }}{{ $note->channel ? ' · '.$note->channel : '' }}</span><span class="mt-1 block text-gray-800 dark:text-gray-200">{{ $note->comment }}</span></li>
        @endforeach
      </ul>
    @endif
  </section>
</div>

<x-ui.chart class="mb-6" :url="route('admin.analytics.series')" title="Views per day" subtitle="Page views and visitors on sharet.africa"
            :ranges="[7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '12 months']" :days="$days" :height="320" />

<div class="mb-6 grid gap-6 xl:grid-cols-3">
  <div class="{{ $card }} overflow-x-auto xl:col-span-2">
    <h2 class="mb-3 font-semibold text-gray-900 dark:text-white">Top pages</h2>
    <table class="min-w-full text-left text-sm">
      <thead><tr class="border-b border-gray-100 text-xs text-gray-500 dark:border-gray-800 dark:text-gray-400">
        <th class="py-2 pr-4 font-medium">Page</th><th class="py-2 pr-4 font-medium">Views</th><th class="py-2 pr-4 font-medium">Visitors</th><th class="py-2 pr-4 font-medium">Time</th><th class="py-2 pr-4 font-medium">Scroll</th><th></th>
      </tr></thead>
      <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
        @forelse ($pages as $p)
          <tr class="text-gray-700 dark:text-gray-300">
            <td class="max-w-[260px] truncate py-2.5 pr-4 font-medium"><a href="{{ url($p->path) }}" target="_blank" rel="noopener" class="hover:underline">{{ $p->path }}</a></td>
            <td class="py-2.5 pr-4">{{ number_format($p->views) }}</td>
            <td class="py-2.5 pr-4">{{ number_format($p->visitors) }}</td>
            <td class="py-2.5 pr-4">{{ $duration($p->avg_ms) }}</td>
            <td class="py-2.5 pr-4">{{ $p->scroll ? round($p->scroll).'%' : '—' }}</td>
            <td class="py-2.5"><a href="{{ route('admin.analytics.heatmap', ['path' => $p->path, 'days' => $days]) }}" class="text-xs font-medium text-orange-600 hover:underline dark:text-orange-400">Heatmap</a></td>
          </tr>
        @empty
          <tr><td colspan="6" class="py-8 text-center text-gray-500 dark:text-gray-400">No page views yet.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>

  <div class="{{ $card }}">
    <h2 class="mb-3 font-semibold text-gray-900 dark:text-white">Most clicked</h2>
    <ul class="divide-y divide-gray-100 text-sm dark:divide-gray-800">
      @forelse ($clicks as $c)
        <li class="flex items-center justify-between gap-3 py-2.5">
          <span class="min-w-0"><span class="block truncate font-medium text-gray-800 dark:text-gray-200">{{ $c->target }}</span><span class="text-xs text-gray-500">{{ $c->path }}</span></span>
          <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ number_format($c->clicks) }}</span>
        </li>
      @empty
        <li class="py-8 text-center text-gray-500 dark:text-gray-400">No clicks yet.</li>
      @endforelse
    </ul>
  </div>
</div>

<div class="grid gap-6 md:grid-cols-2 xl:grid-cols-3">
  @foreach ($tables as [$title, $rows, $empty])
    @php $sum = max(1, $rows->sum('views')); @endphp
    <div class="{{ $card }}">
      <h2 class="mb-3 font-semibold text-gray-900 dark:text-white">{{ $title }}</h2>
      @forelse ($rows as $r)
        <div class="mb-3">
          <div class="mb-1 flex justify-between text-sm"><span class="truncate text-gray-700 dark:text-gray-300">{{ ucfirst($r->label) }}</span><span class="text-gray-500">{{ number_format($r->views) }}</span></div>
          <div class="h-1.5 rounded-full bg-gray-100 dark:bg-white/5"><div class="h-1.5 rounded-full bg-violet-500" style="width: {{ round($r->views / $sum * 100) }}%"></div></div>
        </div>
      @empty
        <p class="py-4 text-sm text-gray-500 dark:text-gray-400">{{ $empty }}</p>
      @endforelse
    </div>
  @endforeach
</div>
@endsection
