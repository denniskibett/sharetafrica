{{-- Scheduled payments (canvas v2.29 screens 5-6): the next 30 days with a plain "short by", each schedule with its mode
     (Auto-pay: Sharet pays; Remind me: you pay), and a one-page form. Auto-pay is approved once with the PIN. --}}
@extends('layouts.app')
@section('title', 'Scheduled payments')

@section('content')
<div x-data="{
       rows: [], up: null, payees: [], loading: true, adding: {{ $prefill ? 'true' : 'false' }}, busy: false, errors: {},
       f: { payee_id: '{{ $prefill ?: '' }}', amount: '', frequency: 'monthly_day', interval: 2, day: '', start_date: '{{ now('Africa/Nairobi')->addDay()->toDateString() }}', end_mode: 'never', end_after: 6, end_date: '', mode: 'auto_pay', pin: '', tag: '', category: '' },
       async load() {
         const r = await (await fetch('{{ route('scheduled.data') }}', { headers: { Accept: 'application/json' } })).json();
         this.rows = r.data; this.up = r.upcoming;
         this.payees = await (await fetch('{{ route('payees.index') }}', { headers: { Accept: 'application/json' } })).json().then(j => j.data);
         this.loading = false;
       },
       async save() {
         this.busy = true; this.errors = {};
         try { await sharet.send('POST', '{{ route('scheduled.store') }}', { ...this.f, day: this.f.frequency === 'monthly_day' ? (this.f.day || null) : null, tag: this.f.tag || undefined, category: this.f.category || undefined }); this.adding = false; this.f.pin = ''; this.f.amount = ''; await this.load(); }
         catch (e) { this.errors = e.errors || {}; }
         this.busy = false;
       },
       async act(id, action) { try { await sharet.send(action === 'delete' ? 'DELETE' : 'POST', '{{ url('pay/scheduled') }}/' + id + (action === 'delete' ? '' : '/' + action)); await this.load(); } catch (e) {} },
     }" x-init="load()" class="mx-auto flex max-w-3xl flex-col gap-5">
  <div class="flex items-center justify-between gap-3">
    <div><h1>Scheduled payments</h1><p class="mt-1 text-sm text-app-muted">Auto-pay takes the money for you. Remind me just nudges you.</p></div>
    <button type="button" @click="adding = !adding" class="flex h-11 items-center gap-2 rounded-full bg-app-lime px-4 text-sm font-semibold text-[#050507]"><x-heroicon-o-plus class="h-5 w-5" /> New schedule</button>
  </div>

  <div x-show="up" x-cloak class="rounded-2xl bg-[#0A0A0C] p-5 text-white">
    <p class="text-sm text-white/60">Next 30 days</p>
    <p class="mt-1 text-3xl font-bold tabular-nums">KES <span x-text="up?.total"></span></p>
    <p class="mt-1 text-sm text-white/60"><span x-text="up?.count"></span> payments · Balance KES <span x-text="up?.balance"></span><template x-if="up?.short_by"><span class="font-semibold text-orange-300"> · short by KES <span x-text="up.short_by"></span></span></template></p>
  </div>

  <form x-show="adding" x-cloak @submit.prevent="save()" class="space-y-4 rounded-2xl border border-app-line bg-app-panel p-5">
    <h2 class="text-base font-semibold">New schedule</h2>
    <label class="block text-sm">To
      <select x-model="f.payee_id" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"><option value="">Choose a saved payee</option><template x-for="p in payees" :key="p.id"><option :value="p.id" x-text="p.name + ' · ' + p.subtitle"></option></template></select>
      <span class="text-xs text-red-600" x-text="errors.payee_id?.[0]"></span>
      <a href="{{ route('dashboard') }}" class="text-xs text-app-muted underline" x-show="!payees.length">Save a payee first, after a payment.</a>
    </label>
    <label class="block text-sm">Amount (KES)<input x-model="f.amount" inputmode="numeric" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3" placeholder="15,000"><span class="text-xs text-red-600" x-text="errors.amount?.[0]"></span></label>
    <div class="text-sm">How often
      <div class="mt-1 flex flex-wrap gap-2">
        @foreach (['once' => 'Once', 'weekly' => 'Weekly', 'every_n_weeks' => 'Every few weeks', 'monthly_day' => 'Monthly', 'last_day_of_month' => 'Last day of month'] as $v => $t)
          <button type="button" @click="f.frequency = '{{ $v }}'" :class="f.frequency === '{{ $v }}' ? 'bg-app-ink text-app-panel' : 'bg-app-tile'" class="h-9 rounded-full px-3 text-xs font-semibold">{{ $t }}</button>
        @endforeach
      </div>
      <div class="mt-2 flex gap-3" x-show="['every_n_weeks','monthly_day'].includes(f.frequency)">
        <label x-show="f.frequency === 'every_n_weeks'" class="text-xs">Every <input type="number" min="2" max="12" x-model="f.interval" class="mx-1 h-9 w-16 rounded-lg border border-app-line bg-app-panel px-2"> weeks</label>
        <label x-show="f.frequency === 'monthly_day'" class="text-xs">On day <input type="number" min="1" max="31" x-model="f.day" placeholder="of first payment" class="mx-1 h-9 w-24 rounded-lg border border-app-line bg-app-panel px-2"> (31 = last day)</label>
      </div>
    </div>
    <div class="grid grid-cols-2 gap-3">
      <label class="block text-sm">First payment<input type="date" x-model="f.start_date" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"><span class="text-xs text-red-600" x-text="errors.start_date?.[0]"></span></label>
      <label class="block text-sm">Ends<select x-model="f.end_mode" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"><option value="never">Never</option><option value="after_n">After some payments</option><option value="on_date">On a date</option></select></label>
      <label x-show="f.end_mode === 'after_n'" class="block text-sm">Number of payments<input type="number" min="1" x-model="f.end_after" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"></label>
      <label x-show="f.end_mode === 'on_date'" class="block text-sm">Last date<input type="date" x-model="f.end_date" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"></label>
    </div>
    <div class="grid grid-cols-2 gap-3">
      <label class="block text-sm">Counted as<select x-model="f.tag" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"><option value="">Same as the payee</option><option value="personal">Personal</option><option value="business">Business</option></select></label>
      <label class="block text-sm">What for<select x-model="f.category" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"><option value="">Same as the payee</option>@foreach (\App\Support\Payees::CATEGORIES as $c)<option>{{ $c }}</option>@endforeach</select></label>
    </div>
    <div class="text-sm">What happens
      <div class="mt-1 grid grid-cols-2 gap-1 rounded-full bg-app-tile p-1 text-sm font-semibold">
        <button type="button" @click="f.mode = 'auto_pay'" :class="f.mode === 'auto_pay' ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-9 rounded-full">Auto-pay</button>
        <button type="button" @click="f.mode = 'remind_me'" :class="f.mode === 'remind_me' ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-9 rounded-full">Remind me</button>
      </div>
    </div>
    <p x-show="f.mode === 'auto_pay'" class="rounded-xl bg-app-tile p-3 text-xs text-app-muted">Auto-pay sends the money on the day (08:00) if your balance covers it. If it does not, we pay nothing, try again at 18:00 and the next morning, then tell you. You enter your PIN once now to approve this schedule. Cancel any time.</p>
    <p x-show="f.mode === 'remind_me'" class="rounded-xl bg-app-tile p-3 text-xs text-app-muted">We message you on the day with a link that opens Send ready to pay. You approve with your PIN then.</p>
    <label x-show="f.mode === 'auto_pay'" class="block text-sm">Your Sharet PIN<input type="password" inputmode="numeric" maxlength="4" x-model="f.pin" autocomplete="off" class="mt-1 h-11 w-40 rounded-xl border border-app-line bg-app-panel px-3 tracking-widest"><span class="block text-xs text-red-600" x-text="errors.pin?.[0]"></span></label>
    <button :disabled="busy" class="h-12 w-full rounded-full bg-app-lime text-sm font-semibold text-[#050507]" x-text="busy ? 'Saving…' : (f.mode === 'auto_pay' ? 'Enter PIN and save' : 'Save')"></button>
  </form>

  <section class="rounded-2xl border border-app-line bg-app-panel p-2">
    <p x-show="loading" class="p-6 text-center text-sm text-app-muted">Loading…</p>
    <p x-show="!loading && !rows.length" x-cloak class="p-6 text-center text-sm text-app-muted">Nothing scheduled yet. Rent, school fees, a weekly allowance: set it once.</p>
    <ul class="divide-y divide-app-line">
      <template x-for="s in rows" :key="s.id">
        <li class="flex flex-wrap items-center gap-3 p-3">
          <span class="flex h-12 w-12 shrink-0 flex-col items-center justify-center rounded-full bg-app-tile text-[11px] font-semibold leading-tight"><span x-text="s.next_label?.split(' ')[0]"></span><span class="text-base" x-text="s.next_label?.split(' ')[1]"></span></span>
          <div class="min-w-0 flex-1"><p class="truncate text-sm font-semibold" x-text="s.payee"></p><p class="truncate text-xs text-app-muted"><span x-text="s.frequency_label"></span><span x-show="s.category" x-text="' · ' + s.category"></span><span x-show="s.status === 'paused'"> · Paused</span></p></div>
          <div class="text-right"><p class="text-sm font-bold tabular-nums">KES <span x-text="s.amount"></span></p><span class="rounded-full px-2 py-0.5 text-[11px] font-semibold" :class="s.mode === 'auto_pay' ? 'bg-app-lime/30' : 'bg-orange-400/20 text-orange-700'" x-text="s.mode_label"></span></div>
          <div class="flex w-full justify-end gap-2 text-xs font-semibold">
            <button type="button" x-show="s.status === 'active'" @click="act(s.id, 'skip')" class="rounded-full bg-app-tile px-3 py-1.5">Skip this time</button>
            <button type="button" x-show="s.status === 'active'" @click="act(s.id, 'pause')" class="rounded-full bg-app-tile px-3 py-1.5">Pause</button>
            <button type="button" x-show="s.status === 'paused'" @click="act(s.id, 'resume')" class="rounded-full bg-app-tile px-3 py-1.5">Turn on</button>
            <button type="button" @click="confirm('Cancel this schedule?') && act(s.id, 'delete')" class="rounded-full px-3 py-1.5 text-red-600">Cancel</button>
          </div>
        </li>
      </template>
    </ul>
  </section>
  <p x-show="up?.short_note" x-cloak class="rounded-xl bg-orange-400/15 p-3 text-sm text-orange-800" x-text="up?.short_note"></p>
</div>
@endsection
