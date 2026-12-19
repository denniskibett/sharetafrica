{{-- One payee (canvas screen 3): totals, history, Send / Edit / Pin / Make recurring, and Delete last and quiet. --}}
@extends('layouts.app')
@section('title', 'Payee')

@section('content')
<div x-data="{
       p: null, edit: false, name: '', category: '', tag: 'personal', forId: 'personal', ask: null,
       async load() { this.p = await (await fetch('{{ route('payees.show', $payeeId) }}', { headers: { Accept: 'application/json' } })).json(); this.name = this.p.name; this.category = this.p.category || ''; this.tag = this.p.tag; this.forId = this.p.for ? String(this.p.for.id) : 'personal'; },
       async save() { try { await sharet.send('PATCH', '/payees/{{ $payeeId }}', { name: this.name, category: this.category || null, tag: this.tag, ...(this.tag === 'business' && this.forId !== 'personal' ? { for: this.forId } : {}) }); this.edit = false; await this.load(); } catch (e) {} },
       async pin() { await sharet.send('PATCH', '/payees/{{ $payeeId }}', { pinned: !this.p.pinned }); await this.load(); },
       async remove(cancel = false) {
         try { await sharet.send('DELETE', '/payees/{{ $payeeId }}' + (cancel ? '?cancel_schedules=1' : '')); window.location = '{{ route('pay.index') }}'; }
         catch (e) { if (e.status === 409) this.ask = e.body?.schedules || []; }
       },
     }" x-init="load()" class="mx-auto flex max-w-2xl flex-col gap-5">
  <a href="{{ route('pay.index') }}" class="text-sm text-app-muted">‹ Transactions</a>
  <template x-if="p">
    <div class="space-y-5">
      <div class="text-center">
        <span class="mx-auto flex h-16 w-16 items-center justify-center rounded-full text-lg font-bold text-white" :style="'background:' + (p.colour || '#2F5FE0')"><template x-if="p.logo"><img :src="p.logo" alt="" class="h-10 w-10 object-contain"></template><span x-show="!p.logo" x-text="p.initials"></span></span>
        <h1 class="mt-2" x-text="p.name"></h1><p class="text-sm text-app-muted" x-text="p.subtitle"></p>
        <p class="mt-1 flex justify-center gap-2 text-xs"><span x-show="p.category" class="rounded-full bg-app-tile px-2 py-0.5 font-semibold" x-text="p.category"></span><span class="rounded-full bg-app-tile px-2 py-0.5 font-semibold capitalize" x-text="p.for ? p.for.name : p.tag"></span></p>
      </div>
      <div class="grid grid-cols-2 gap-3"><div class="rounded-2xl border border-app-line bg-app-panel p-4"><p class="text-xs text-app-muted">This month</p><p class="font-bold tabular-nums">KES <span x-text="p.month_total"></span></p></div><div class="rounded-2xl border border-app-line bg-app-panel p-4"><p class="text-xs text-app-muted">This year</p><p class="font-bold tabular-nums">KES <span x-text="p.year_total"></span></p></div></div>
      <div class="flex flex-wrap gap-2 text-sm font-semibold">
        <a :href="'{{ route('dashboard') }}?panel=send&' + new URLSearchParams({ type: p.type, ...Object.fromEntries(Object.entries(p.destination).filter(([k, v]) => typeof v === 'string')) })" class="flex h-11 items-center rounded-full bg-app-lime px-5 text-[#050507]">Send</a>
        <button type="button" @click="edit = !edit" class="h-11 rounded-full bg-app-tile px-5">Edit</button>
        <button type="button" @click="pin()" class="h-11 rounded-full bg-app-tile px-5" x-text="p.pinned ? 'Unpin' : 'Pin'"></button>
        <a :href="'{{ route('scheduled.page') }}?payee=' + p.id" class="flex h-11 items-center rounded-full bg-app-tile px-5">Make recurring</a>
      </div>
      <form x-show="edit" x-cloak @submit.prevent="save()" class="space-y-3 rounded-2xl border border-app-line bg-app-panel p-4 text-sm">
        <label class="block">Name<input x-model="name" maxlength="80" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"></label>
        <label class="block">What for<select x-model="category" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"><option value="">None</option>@foreach (\App\Support\Payees::CATEGORIES as $c)<option>{{ $c }}</option>@endforeach</select></label>
        <div class="grid grid-cols-2 gap-1 rounded-full bg-app-tile p-1 font-semibold"><button type="button" @click="tag = 'personal'" :class="tag === 'personal' ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-9 rounded-full">Personal</button><button type="button" @click="tag = 'business'" :class="tag === 'business' ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-9 rounded-full">Business</button></div>
        @php $mine = \App\Business\Businesses::memberships(auth()->user()); @endphp
        @if ($mine->isNotEmpty())
          <label class="block">Usually for<select x-model="forId" @change="tag = forId === 'personal' ? 'personal' : 'business'" class="mt-1 h-11 w-full rounded-xl border border-app-line bg-app-panel px-3"><option value="personal">Personal</option>@foreach ($mine as $m)<option value="{{ $m->company_id }}">{{ $m->company->name }}</option>@endforeach</select></label>
        @endif
        <button class="h-11 w-full rounded-full bg-app-lime font-semibold text-[#050507]">Save</button>
      </form>
      <div x-show="p.schedules.length" class="rounded-2xl border border-app-line bg-app-panel p-4 text-sm"><p class="font-semibold">Scheduled</p><template x-for="s in p.schedules"><p class="mt-1 text-app-muted" x-text="s.frequency_label + ' · KES ' + s.amount + ' · ' + s.mode_label"></p></template></div>
      <div class="rounded-2xl border border-app-line bg-app-panel px-4"><template x-for="h in p.history" :key="h.uuid"><a :href="h.url" class="flex justify-between border-b border-app-line py-3 text-sm last:border-0"><span><span class="font-medium" x-text="h.date"></span> <span class="text-xs text-app-muted">Sent</span></span><span class="font-bold tabular-nums text-app-out" x-text="h.signed.replace('−', '− KES ')"></span></a></template><p x-show="!p.history.length" class="py-6 text-center text-sm text-app-muted">No payments to this payee yet.</p></div>
      <div x-show="ask" x-cloak class="rounded-2xl bg-red-50 p-4 text-sm text-red-800"><p>This payee has scheduled payments. Delete it and cancel them too?</p><button type="button" @click="remove(true)" class="mt-2 h-10 rounded-full bg-red-600 px-4 font-semibold text-white">Delete and cancel schedules</button></div>
      <div class="text-center"><button type="button" @click="confirm('Delete this payee?') && remove()" class="text-sm text-red-600">Delete payee</button><p class="mt-1 text-xs text-app-muted">Deleting keeps your past payments in Activity.</p></div>
    </div>
  </template>
</div>
@endsection
