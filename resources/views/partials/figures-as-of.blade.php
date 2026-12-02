{{-- "Figures as of 10:42 · Refresh": day-long figures are kept for 6 hours (App\Support\DayCache) --}}
<p class="text-xs text-gray-500 dark:text-gray-400">Figures as of {{ $at->timezone('Africa/Nairobi')->format('j M, H:i') }} (kept {{ \App\Support\DayCache::HOURS }} hours) ·
  <a href="{{ request()->fullUrlWithQuery(['refresh' => 1]) }}" class="font-medium underline">Refresh</a></p>
