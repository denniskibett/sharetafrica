{{-- "This month" beside the wallet (W01): money in, money out, fees and charges, today's use of the daily limit and a
     Statement button (the full activity list). Personal only: a business's figures are never these. Needs the Alpine `stats` (pay.index JSON). --}}
<section class="flex flex-col gap-4 rounded-[20px] border border-app-line bg-app-panel p-5 md:p-6" aria-labelledby="this-month">
  <h2 id="this-month" class="text-base font-semibold">This month</h2>
  <dl class="divide-y divide-app-line text-sm">
    @foreach ([['Money in', 'month_in', '+KES ', 'text-app-in'], ['Money out', 'month_out', '−KES ', 'text-app-out'], ['Fees and charges', 'month_fees', 'KES ', 'text-app-soft']] as [$label, $key, $prefix, $tone])
      <div class="flex min-h-[44px] items-center justify-between gap-3 py-2">
        <dt class="text-app-muted">{{ $label }}</dt>
        <dd class="stat-num {{ $tone }}" x-text="stats.{{ $key }} === undefined ? '—' : '{{ $prefix }}' + stats.{{ $key }}"></dd>
      </div>
    @endforeach
  </dl>
  <div>
    <div class="flex items-baseline justify-between text-sm">
      <span class="flex items-center gap-2 text-app-soft"><x-heroicon-o-shield-check class="h-5 w-5" /> Today's limit</span>
      <span class="app-mono text-xs tabular-nums text-app-muted" x-text="(stats.today_used ?? '0.00') + ' of ' + (stats.per_day ?? '—')"></span>
    </div>
    <div class="mt-2 h-1.5 rounded-full bg-app-tile"><div class="h-1.5 rounded-full bg-app-accent" :style="`width: ${stats.today_percent ?? 0}%`"></div></div>
    <p class="mt-2 text-xs text-app-muted" x-text="'Up to KES ' + (stats.per_order ?? '—') + ' per payment.'"></p>
  </div>
  <a href="{{ route('pay.index') }}" class="mt-auto inline-flex min-h-[44px] items-center justify-center gap-2 rounded-full border border-app-line px-5 text-sm font-semibold hover:bg-app-tile"><x-heroicon-o-arrow-down-tray class="h-[18px] w-[18px]" />Statement</a>
</section>
