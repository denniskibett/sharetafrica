{{-- The wallet card, as designed on the canvas (W01 web home): an ink card with "Available balance" (an eye hides the
     figure; the real balance shows at once, no count-up), the @name and the paybill + account number as chips that copy
     on tap, then Add money (lime), Send or pay, Request and Withdraw, which open the money panel.
     In a business (v2.29 switcher) the card is the business's: its name with a "Business" badge, its wallet, its @name and its
     account number; money moves for a business happen in Fund this business, so the personal panel actions are not offered.
     Needs Alpine `wallet`. --}}
@php
    $pill = 'inline-flex min-h-[44px] items-center gap-2 rounded-full bg-white/[0.08] px-3.5 py-2 text-[13px] text-white/85 transition hover:bg-white/[0.14] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#D4FF3D]';
    $actions = [
        ['Add money', 'plus', "{ mode: 'receive', from: 'mpesa' }", true],
        ['Send or pay', 'arrow-up-right', "{ mode: 'send' }", false],
        ['Request', 'arrow-down-left', "{ mode: 'receive', from: 'sharet' }", false],
        ['Withdraw', 'arrow-down-tray', "{ mode: 'withdraw' }", false],
    ];
    if ($business) {
        $cardWallet = $business->walletUser();
        $cardHandle = \App\Support\Handle::for($cardWallet);
        $cardBalance = \App\Ledger\Money::format(app(\App\Ramp\RampOrders::class)->walletBalance($cardWallet));
        $account = \App\Business\Businesses::accountNumber($business);
        $account = $account ? ['paybill' => $account['paybill'], 'account' => $account['account']] : null;
    } else {
        $cardHandle = $handle;
        $cardBalance = $wallet;
        // Your own account number on Sharet's paybill (Cloud9 underneath, never named): shown once it exists; made in Add money
        $account = \App\Support\AccountNumber::for($user, create: false);
    }
    $cloud9 = filled(\App\Services\Integrations::credentials('cloud9')['api_key'] ?? null);
@endphp
<section class="flex flex-col gap-5 rounded-[20px] bg-[#0A0A0C] p-5 text-[#F4F4F0] md:p-6"
     aria-label="{{ $business ? $business->name.' wallet' : 'Your wallet' }}"
     x-data="{ hidden: $persist(false).as('walletHidden'), shown: @js($business ? $cardBalance : null) ?? wallet, copy(text, what) { navigator.clipboard?.writeText(text); sharet.toast(what + ' copied') } }"
     @if (! $business) x-init="$watch('wallet', w => shown = w)" @endif>{{-- the real balance at once: a count-up showed passing amounts that read as a wrong balance --}}
  <div>
    <p class="flex flex-wrap items-center gap-2 text-[13px] text-white/60">
      @if ($business)
        <span class="rounded-full bg-[#D4FF3D] px-2 py-0.5 text-[10.5px] font-semibold uppercase tracking-wide text-[#050507]">Business</span>
        <span class="max-w-full truncate font-medium text-white/85">{{ $business->name }}</span>
        <span aria-hidden="true">·</span>
      @endif
      Available balance
      <button type="button" @click="hidden = !hidden" class="flex h-11 w-11 items-center justify-center rounded-full text-white hover:bg-white/10 sm:h-8 sm:w-8" :aria-label="hidden ? 'Show balance' : 'Hide balance'" :aria-pressed="hidden">
        <x-heroicon-o-eye x-show="!hidden" class="h-4 w-4" /><x-heroicon-o-eye-slash x-show="hidden" x-cloak class="h-4 w-4" />
      </button>
      @if (config('rails.default') === 'simulator')<span class="rounded-full bg-orange-400/15 px-2 py-0.5 text-[11px] font-semibold text-orange-300">Test mode</span>@endif
    </p>
    <p class="rv-balance mt-1 text-[clamp(34px,6vw,46px)] text-[#D4FF3D]" x-text="hidden ? '••••••' : 'KES ' + shown">KES {{ $cardBalance }}</p>
  </div>
  <div class="flex flex-wrap gap-2">
    <button type="button" @click="copy('{{ '@'.$cardHandle }}', 'Your @name')" class="{{ $pill }}" aria-label="Copy the @name {{ $cardHandle }}">
      <x-heroicon-o-at-symbol class="h-4 w-4" />{{ $cardHandle }}<x-heroicon-o-document-duplicate class="h-4 w-4 opacity-60" />
    </button>
    @if ($account)
      <button type="button" @click="copy('{{ $account['account'] }}', 'The account number')" class="{{ $pill }}" aria-label="Copy the account number on paybill {{ $account['paybill'] }}">
        <x-heroicon-o-hashtag class="h-4 w-4" /><span class="app-num">Paybill {{ $account['paybill'] }} · Account {{ \App\Support\AccountNumber::format($account['account']) }}</span><x-heroicon-o-document-duplicate class="h-4 w-4 opacity-60" />
      </button>
    @elseif ($cloud9 && ! $business)
      <button type="button" @click="sharet.panel('money', { mode: 'receive', from: 'account' })" class="{{ $pill }}"><x-heroicon-o-hashtag class="h-4 w-4" />Get my account number</button>
    @endif
  </div>
  @if ($business)
    <div class="flex flex-wrap gap-2">
      <a href="{{ route('businesses.fund') }}" class="inline-flex min-h-[44px] items-center gap-2 rounded-full bg-[#D4FF3D] px-5 text-sm font-semibold text-[#050507]"><x-heroicon-o-plus class="h-[18px] w-[18px]" />Fund this business</a>
      <form method="POST" action="{{ route('businesses.switch') }}">@csrf<button name="business" value="personal" class="inline-flex min-h-[44px] items-center gap-2 rounded-full border border-white/30 px-5 text-sm font-semibold text-white hover:bg-white/10"><x-heroicon-o-user class="h-[18px] w-[18px]" />Back to Personal</button></form>
    </div>
  @else
    <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap">
      @foreach ($actions as [$label, $icon, $payload, $primary])
        <button type="button" @click="sharet.panel('money', {{ $payload }})" @class(['inline-flex min-h-[44px] items-center justify-center gap-2 rounded-full px-5 text-sm font-semibold transition', 'bg-[#D4FF3D] text-[#050507] hover:brightness-95' => $primary, 'border border-white/30 text-white hover:bg-white/10' => ! $primary])>
          <x-dynamic-component :component="'heroicon-o-'.$icon" class="h-[18px] w-[18px]" />{{ $label }}
        </button>
      @endforeach
    </div>
  @endif
</section>
