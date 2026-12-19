{{-- The account menu, shared by the desktop header dropdown and the phone "Account" sheet: transactions, website, requests,
     business settings and developer tools for those lanes, the designed features that are coming (read-only previews), then the account and Help. --}}
@php
    $user = auth()->user();
    $link = 'flex items-center gap-3 rounded-lg px-3 py-2.5 text-app-soft hover:bg-app-tile hover:text-app-ink';
@endphp
<div class="flex flex-col gap-0.5 text-sm">
  <a href="{{ route('pay.index') }}" class="{{ $link }}"><x-heroicon-o-arrows-right-left class="h-5 w-5" /> Transactions</a>
  <a href="{{ route('home') }}" class="{{ $link }}"><x-heroicon-o-globe-alt class="h-5 w-5" /> Sharet website</a>
  <a href="{{ route('requests') }}" class="{{ $link }}"><x-heroicon-o-arrow-down-left class="h-5 w-5" /> Request and split</a>
  <a href="{{ route('scheduled.page') }}" class="{{ $link }}"><x-heroicon-o-calendar-days class="h-5 w-5" /> Scheduled payments</a>
  <a href="{{ route('budgets.page') }}" class="{{ $link }}"><x-heroicon-o-chart-pie class="h-5 w-5" /> Budgets and Savings</a>
  {{-- Every verified account holder can add a business from here (App\Business\Businesses::add); Developer access is the developer lane --}}
  @if ($user->company_id)<a href="{{ route('settings.company') }}" class="{{ $link }}"><x-heroicon-o-building-storefront class="h-5 w-5" /> Business settings</a>
  <a href="{{ route('businesses.fund') }}" class="{{ $link }}"><x-heroicon-o-banknotes class="h-5 w-5" /> Fund this business</a>@endif
  <a href="{{ route('businesses.create') }}" class="{{ $link }}"><x-heroicon-o-plus-circle class="h-5 w-5" /> Add a business</a>
  @cannot('developer.api_keys')<a href="{{ route('onboarding.developer') }}" class="{{ $link }}"><x-heroicon-o-code-bracket class="h-5 w-5" /> Developer access</a>@endcannot
  @canany(['developer.api_keys', 'merchant.accept'])
    <a href="{{ route('api-keys.index') }}" class="{{ $link }}"><x-heroicon-o-key class="h-5 w-5" /> API keys</a>
    <a href="{{ route('docs') }}" class="{{ $link }}"><x-heroicon-o-code-bracket class="h-5 w-5" /> Developer docs</a>
  @endcanany
  <div class="my-1 border-t border-app-line"></div>
  @foreach ([['card', 'credit-card', 'Card'], ['abroad', 'globe-europe-africa', 'Send abroad']] as [$soonRoute, $soonIcon, $soonLabel])
    <a href="{{ route($soonRoute) }}" class="{{ $link }}"><x-dynamic-component :component="'heroicon-o-'.$soonIcon" class="h-5 w-5" /> {{ $soonLabel }}
      <span class="ml-auto rounded-full bg-app-wait/15 px-2 py-0.5 text-[10.5px] font-semibold text-app-wait">Soon</span></a>
  @endforeach
  <div class="my-1 border-t border-app-line"></div>
  <a href="{{ route('profile.show') }}" class="{{ $link }}"><x-heroicon-o-user-circle class="h-5 w-5" /> Profile</a>
  <a href="{{ route('profile.edit') }}" class="{{ $link }}"><x-heroicon-o-cog-6-tooth class="h-5 w-5" /> Account settings</a>
  <a href="{{ route('profile.edit') }}#verification" class="{{ $link }}"><x-heroicon-o-identification class="h-5 w-5" /> Verification
    @unless (in_array($user->kyc_level, ['basic', 'standard'], true))<span class="ml-auto h-2 w-2 rounded-full bg-amber-500" aria-label="To do"></span>@endunless</a>
  <a href="{{ route('connections.index') }}" class="{{ $link }}"><x-heroicon-o-link class="h-5 w-5" /> Connected apps</a>
  <a href="{{ route('help') }}" class="{{ $link }}"><x-heroicon-o-lifebuoy class="h-5 w-5" /> Help</a>
  <form method="POST" action="{{ route('logout') }}" class="mt-1 border-t border-app-line pt-1">
    @csrf
    <button type="submit" class="flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-app-danger hover:bg-app-tile"><x-heroicon-o-arrow-left-start-on-rectangle class="h-5 w-5" /> Sign out</button>
  </form>
</div>
