{{-- Personal/Business and "what for" on one payment, with a menu to change it (v2.32). Needs the Alpine object named by
     $expr (RampOrder::present()). "Always" also updates (or creates) the saved payee, so the next payment starts that way. --}}
<span x-data="{ menu: false, always: false,
       async set(body) { try { const r = await sharet.send('PATCH', '/pay/' + {{ $expr }}.uuid + '/tag', { ...body, always: this.always }); {{ $expr }}.tag = r.order.tag; {{ $expr }}.for = r.order.for; {{ $expr }}.category = r.order.category; this.menu = false; } catch (e) {} } }"
      x-show="{{ $expr }}.taggable" x-cloak class="relative shrink-0" @click.stop.prevent @keydown.escape="menu = false">
  <button type="button" @click="menu = !menu" :aria-expanded="menu" aria-label="Change Personal or Business"
          class="flex h-6 items-center gap-1 rounded-full px-2 text-[11px] font-semibold"
          :class="{{ $expr }}.tag === 'business' ? 'bg-app-pay/15 text-app-pay' : 'bg-app-tile text-app-muted'">
    <span x-text="{{ $expr }}.tag === 'business' ? ({{ $expr }}.for ? {{ $expr }}.for.name : 'Business') : 'Personal'"></span><span x-show="{{ $expr }}.category" x-text="'· ' + {{ $expr }}.category"></span>
  </button>
  <div x-show="menu" x-cloak @click.outside="menu = false" class="absolute right-0 z-30 mt-1 w-60 space-y-2 rounded-xl border border-app-line bg-app-panel p-3 text-left shadow-lg">
    <div class="grid grid-cols-2 gap-1 rounded-full bg-app-tile p-1 text-xs font-semibold">
      <button type="button" @click="set({ tag: 'personal' })" :class="{{ $expr }}.tag !== 'business' ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-8 rounded-full">Personal</button>
      <button type="button" @click="set({ tag: 'business' })" :class="{{ $expr }}.tag === 'business' ? 'bg-app-panel shadow-sm' : 'text-app-muted'" class="h-8 rounded-full">Business</button>
    </div>
    @foreach (\App\Business\Businesses::memberships(auth()->user()) as $m)
      <button type="button" @click="set({ for: '{{ $m->company_id }}' })" :class="{{ $expr }}.for?.id === {{ $m->company_id }} ? 'bg-app-tile font-semibold' : 'text-app-muted'" class="block h-8 w-full rounded-lg px-2 text-left text-xs">For {{ $m->company->name }}</button>
    @endforeach
    <label class="block text-xs text-app-muted">What for
      <select @change="set({ category: $event.target.value })" class="mt-1 h-9 w-full rounded-lg border border-app-line bg-app-panel px-2 text-sm text-app-ink">
        <option value="" :selected="!{{ $expr }}.category">None</option>
        @foreach (\App\Support\Payees::CATEGORIES as $c)<option value="{{ $c }}" :selected="{{ $expr }}.category === '{{ $c }}'">{{ $c }}</option>@endforeach
      </select>
    </label>
    <label class="flex items-center gap-2 text-xs"><input type="checkbox" x-model="always" class="rounded"> Always tag this payee this way</label>
  </div>
</span>
