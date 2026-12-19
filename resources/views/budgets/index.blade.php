{{-- Budgets (canvas v2.30 screens 9-11): four envelopes, the Savings pot, round-ups, reminders, and last month's recap.
     Spending budgets only track: amber from 80%, red from 100%, and Sharet never blocks a payment. --}}
@extends('layouts.app')
@section('title', 'Budgets')

@section('content')
<div x-data="{
       d: null, pot: null, recap: null, tab: 'budgets', edit: null, amount: '', cats: [], pin: '', move: '', busy: false, errors: {},
       tone: { ok: '#0A0A0C', amber: '#D97706', red: '#C82828' },
       async load() {
         this.d = await (await fetch('{{ route('budgets.data') }}', { headers: { Accept: 'application/json' } })).json();
         this.pot = await (await fetch('{{ route('budgets.savings') }}', { headers: { Accept: 'application/json' } })).json();
         this.recap = await (await fetch('{{ route('budgets.recap') }}', { headers: { Accept: 'application/json' } })).json();
       },
       ring(b) { return b.kind === 'savings' ? '#4D6B00' : this.tone[b.state]; },
       open(b) { this.edit = b.kind; this.amount = String(b.amount_cents / 100); this.cats = b.categories || []; },
       async saveBudget(kind) { try { await sharet.send('PATCH', '/budgets/' + kind, { amount: this.amount, ...(kind !== 'savings' && { categories: this.cats }) }); this.edit = null; await this.load(); } catch (e) {} },
       async moveMoney(dir) {
         this.busy = true; this.errors = {};
         try { await sharet.send('POST', '/budgets/savings/' + dir, { amount: this.move, pin: this.pin, key: crypto.randomUUID() }); this.move = ''; this.pin = ''; await this.load(); } catch (e) { this.errors = e.errors || {}; }
         this.busy = false;
       },
       async roundUps() { await sharet.send('POST', '/budgets/savings/round-ups', { enabled: !this.pot.round_ups }); await this.load(); },
       async rhythm(r) { await sharet.send('POST', '/budgets/savings/reminders', { rhythm: r }); await this.load(); },
     }" x-init="load()" class="mx-auto flex max-w-3xl flex-col gap-5">
  <div class="flex items-end justify-between"><div><h1>Budgets</h1><p class="mt-1 text-sm text-app-muted" x-text="d ? d.month_label + ' · ' + d.days_left + ' days left' : ''"></p></div>
    <div class="flex gap-1 rounded-full bg-app-tile p-1 text-sm">
      <button type="button" @click="tab = 'budgets'" :class="tab === 'budgets' ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-8 rounded-full px-3 font-medium">Budgets</button>
      <button type="button" @click="tab = 'savings'" :class="tab === 'savings' ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-8 rounded-full px-3 font-medium">Savings</button>
      <button type="button" @click="tab = 'recap'" :class="tab === 'recap' ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-8 rounded-full px-3 font-medium">Recap</button>
    </div></div>

  <div x-show="tab === 'budgets'" class="space-y-3">
    <template x-for="b in d?.budgets || []" :key="b.kind">
      <div class="rounded-2xl border bg-app-panel p-4" :class="b.state === 'red' ? 'border-red-500' : 'border-app-line'">
        <button type="button" @click="b.kind === 'savings' ? tab = 'savings' : open(b)" class="flex w-full items-center gap-4 text-left">
          <span class="relative h-16 w-16 shrink-0"><svg width="64" height="64"><circle cx="32" cy="32" r="26" fill="none" stroke="#E6E6E1" stroke-width="7"/><circle cx="32" cy="32" r="26" fill="none" :stroke="ring(b)" stroke-width="7" stroke-dasharray="163" :stroke-dashoffset="163 - 163 * Math.min(100, b.percent) / 100" stroke-linecap="round" transform="rotate(-90 32 32)"/></svg><span class="absolute inset-0 flex items-center justify-center text-[13px] font-semibold" x-text="b.percent + '%'"></span></span>
          <span class="min-w-0 flex-1"><span class="block text-sm font-semibold" x-text="b.name"></span><span class="block text-xs text-app-muted" x-text="b.text"></span>
            <span x-show="b.state === 'amber'" class="text-xs font-semibold text-amber-600">Nearly there</span><span x-show="b.state === 'red'" class="text-xs font-semibold text-red-600" x-text="b.over_by ? 'KES ' + b.over_by + ' over' : 'Used up'"></span></span>
        </button>
        <form x-show="edit === b.kind" x-cloak @submit.prevent="saveBudget(b.kind)" class="mt-3 space-y-2 border-t border-app-line pt-3 text-sm">
          <label class="block">Monthly limit (KES)<input x-model="amount" inputmode="numeric" class="mt-1 h-10 w-44 rounded-lg border border-app-line bg-app-panel px-3"></label>
          <div x-show="b.kind !== 'savings'"><p class="text-xs text-app-muted">Counts these categories (none ticked = all of its payments)</p><div class="mt-1 flex flex-wrap gap-2">@foreach (\App\Support\Payees::CATEGORIES as $c)<label class="flex items-center gap-1 rounded-full bg-app-tile px-2 py-1 text-xs"><input type="checkbox" value="{{ $c }}" x-model="cats"> {{ $c }}</label>@endforeach</div></div>
          <button class="h-10 rounded-full bg-app-lime px-5 text-sm font-semibold text-[#050507]">Save</button>
        </form>
      </div>
    </template>
    <p class="rounded-xl bg-app-tile p-3 text-xs text-app-muted" x-text="d?.note"></p>
  </div>

  <div x-show="tab === 'savings'" x-cloak class="space-y-4">
    <div class="rounded-2xl bg-[#0A0A0C] p-6 text-center text-white"><p class="text-sm text-white/60">In your savings pot</p><p class="mt-1 text-4xl font-bold tabular-nums">KES <span x-text="pot?.pot"></span></p>
      <div class="mx-auto mt-4 h-2 max-w-xs overflow-hidden rounded-full bg-white/20"><i class="block h-full rounded-full bg-[#D4FF3D]" :style="'width:' + (pot?.percent || 0) + '%'"></i></div>
      <p class="mt-2 text-sm text-white/60">KES <span x-text="pot?.saved_this_month"></span> of <span x-text="pot?.target"></span> this month</p></div>
    <form @submit.prevent class="space-y-2 rounded-2xl border border-app-line bg-app-panel p-4 text-sm">
      <div class="flex flex-wrap gap-2"><input x-model="move" inputmode="numeric" placeholder="Amount (KES)" class="h-11 w-40 rounded-xl border border-app-line bg-app-panel px-3"><input type="password" x-model="pin" maxlength="4" inputmode="numeric" placeholder="PIN" class="h-11 w-24 rounded-xl border border-app-line bg-app-panel px-3 tracking-widest">
        <button :disabled="busy" @click="moveMoney('add')" class="h-11 rounded-full bg-app-lime px-5 font-semibold text-[#050507]">Add to pot</button><button :disabled="busy" @click="moveMoney('withdraw')" class="h-11 rounded-full bg-app-tile px-5 font-semibold">Withdraw</button></div>
      <p class="text-xs text-red-600" x-text="errors.amount?.[0] || errors.pin?.[0]"></p>
      <p class="text-xs text-app-muted">Savings are set apart from your balance: payments cannot spend them. Withdraw any time, free.</p>
    </form>
    <div class="flex items-center gap-3 rounded-2xl bg-[#EEF7D2] p-4 text-[#0A0A0C]" x-show="pot?.streak"><span class="text-2xl">🔥</span><div><p class="text-sm font-semibold" x-text="pot?.streak + ' month' + (pot?.streak === 1 ? '' : 's') + ' on target'"></p><p class="text-xs" x-text="pot?.next_reminder"></p></div></div>
    <div class="space-y-3 rounded-2xl border border-app-line bg-app-panel p-4 text-sm">
      <div class="flex items-center justify-between gap-3"><div><p class="font-semibold">Round-ups</p><p class="text-xs text-app-muted">Round each wallet payment up to the next KES 10 and save the change</p></div>
        <button type="button" role="switch" :aria-checked="pot?.round_ups" @click="roundUps()" class="h-8 w-14 rounded-full p-1" :class="pot?.round_ups ? 'bg-app-ink' : 'bg-app-tile'"><i class="block h-6 w-6 rounded-full bg-[#D4FF3D] transition" :class="pot?.round_ups ? 'translate-x-6' : ''"></i></button></div>
      <div class="border-t border-app-line pt-3"><p class="font-semibold">Remind me to save</p>
        <div class="mt-2 grid grid-cols-3 gap-1 rounded-full bg-app-tile p-1 text-xs font-semibold"><template x-for="r in ['weekly','monthly','off']"><button type="button" @click="rhythm(r)" :class="pot?.rhythm === r ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-8 rounded-full capitalize" x-text="r"></button></template></div>
        <button type="button" @click="open(pot)" class="mt-3 text-xs font-semibold underline">Change monthly target (KES <span x-text="pot?.target"></span>)</button>
        <form x-show="edit === 'savings'" x-cloak @submit.prevent="saveBudget('savings')" class="mt-2 flex gap-2"><input x-model="amount" inputmode="numeric" class="h-10 w-36 rounded-lg border border-app-line bg-app-panel px-3"><button class="h-10 rounded-full bg-app-lime px-4 text-sm font-semibold text-[#050507]">Save</button></form></div>
    </div>
    <ul class="divide-y divide-app-line rounded-2xl border border-app-line bg-app-panel px-4 text-sm"><template x-for="m in pot?.moves || []"><li class="flex justify-between py-2.5"><span><span x-text="m.direction === 'in' ? (m.source === 'roundup' ? 'Round-up' : 'Added') : 'Withdrawn'"></span> <span class="text-xs text-app-muted" x-text="m.date"></span></span><span class="font-semibold tabular-nums" :class="m.direction === 'in' ? 'text-app-in' : ''" x-text="m.signed"></span></li></template></ul>
  </div>

  <div x-show="tab === 'recap'" x-cloak class="space-y-3">
    <div class="rounded-2xl bg-[#0A0A0C] p-6 text-white"><p class="text-sm text-white/60" x-text="'Your ' + recap?.month_label"></p><p class="mt-1 text-4xl font-bold tabular-nums">KES <span x-text="recap?.spent"></span></p><p class="text-sm text-white/60" x-text="'spent across ' + recap?.payments + ' payments'"></p><p class="mt-3 text-sm text-[#D4FF3D]" x-text="recap?.vs_last_month?.text"></p></div>
    <div class="rounded-2xl border border-app-line bg-app-panel p-4 text-sm"><template x-for="c in recap?.top_categories || []"><div class="flex justify-between py-1.5"><span x-text="c.category"></span><span class="font-semibold tabular-nums" x-text="'KES ' + c.amount"></span></div></template></div>
    <div class="grid grid-cols-2 gap-3 text-sm"><div class="rounded-2xl border border-app-line bg-app-panel p-4"><p class="text-xs text-app-muted">Budgets on track</p><p class="font-semibold" x-text="recap?.budgets_on_track + ' of ' + recap?.budgets_total"></p></div><div class="rounded-2xl border border-app-line bg-app-panel p-4"><p class="text-xs text-app-muted">Saved</p><p class="font-semibold text-app-in" x-text="'+ KES ' + recap?.saved"></p></div></div>
    <p class="text-center text-xs text-app-muted">Only you see this.</p>
  </div>
</div>
@endsection
