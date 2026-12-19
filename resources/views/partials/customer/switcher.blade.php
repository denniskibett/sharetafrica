{{-- Which account you are in: Personal or one of your businesses (v2.29). The current one is always named, with a
     "Business" badge, so personal and business money are never confused. POST /businesses/switch sets users.company_id. --}}
@php
    $switch = app(\App\Business\Businesses::class)->listing(auth()->user());
    $now = $switch['current'];
@endphp
<div class="relative order-3 shrink-0 md:order-3" x-data="{ open: false }" @click.outside="open = false">
  <button type="button" @click="open = !open" aria-label="Switch account" class="flex h-11 max-w-[190px] items-center gap-2 rounded-full border border-app-line bg-app-panel px-3 text-sm font-medium text-app-ink hover:bg-app-tile">
    @if ($now)
      <span class="rounded-full bg-[#D4FF3D] px-2 py-0.5 text-[10.5px] font-semibold uppercase tracking-wide text-[#050507]">Business</span>
      <span class="truncate">{{ $now['name'] }}</span>
    @else
      <x-heroicon-o-user class="h-4 w-4 shrink-0" /><span class="truncate">Personal</span>
    @endif
    <x-heroicon-o-chevron-down class="h-4 w-4 shrink-0 text-app-muted" />
  </button>
  <div x-show="open" x-cloak x-transition class="absolute left-0 mt-3 w-72 rounded-2xl border border-app-line bg-app-panel p-2 text-app-ink shadow-xl">
    <form method="POST" action="{{ route('businesses.switch') }}" class="flex flex-col gap-0.5">
      @csrf
      <button name="business" value="personal" class="flex items-center justify-between rounded-lg px-3 py-2.5 text-left text-sm hover:bg-app-tile {{ $now ? '' : 'font-semibold' }}">
        <span>Personal<span class="block text-xs font-normal text-app-muted">{{ $switch['personal']['name'] }} · KES {{ $switch['personal']['balance'] }}</span></span>
        @unless ($now)<x-heroicon-o-check class="h-4 w-4" />@endunless
      </button>
      @foreach ($switch['businesses'] as $b)
        <button name="business" value="{{ $b['id'] }}" class="flex items-center justify-between rounded-lg px-3 py-2.5 text-left text-sm hover:bg-app-tile {{ $b['current'] ? 'font-semibold' : '' }}">
          <span>{{ $b['name'] }} <span class="rounded-full bg-app-tile px-1.5 py-0.5 text-[10px] font-semibold uppercase">Business</span>
            <span class="block text-xs font-normal text-app-muted">{{ ucfirst($b['role']) }} · KES {{ $b['balance'] }}</span></span>
          @if ($b['current'])<x-heroicon-o-check class="h-4 w-4" />@endif
        </button>
      @endforeach
    </form>
    <div class="mt-1 border-t border-app-line pt-1">
      <a href="{{ route('businesses.create') }}" class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm text-app-soft hover:bg-app-tile hover:text-app-ink"><x-heroicon-o-plus class="h-5 w-5" /> Add a business</a>
      @if ($now)<a href="{{ route('businesses.fund') }}" class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm text-app-soft hover:bg-app-tile hover:text-app-ink"><x-heroicon-o-banknotes class="h-5 w-5" /> Fund this business</a>@endif
    </div>
  </div>
</div>
