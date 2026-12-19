{{-- Add a business from the personal account (v2.29). The person becomes its owner; verification follows in Business settings. --}}
@extends('layouts.app')
@section('title', 'Add a business')

@section('content')
<div class="mx-auto max-w-xl py-2 md:py-8">
  <h1>Add a business</h1>
  <p class="mt-2 text-[15px] text-app-muted">A business has its own Sharet wallet, @name and number, apart from your personal money. You are its owner, and you can add more than one business. Your personal account stays as it is.</p>

  @if ($blocked)
    <div class="mt-6 rounded-2xl border border-app-accent/40 bg-app-panel p-4">
      <p class="font-semibold">Verify your personal account first</p>
      <p class="mt-1 text-sm text-app-muted">{{ $blocked }}</p>
      <a href="{{ route('profile.edit') }}#verification" class="mt-3 inline-flex h-11 items-center rounded-full bg-app-lime px-6 text-sm font-semibold text-[#050507]">Verify now</a>
    </div>
  @else
    <form method="POST" action="{{ route('businesses.store') }}" class="mt-6 space-y-4 rounded-[24px] bg-app-panel p-5 md:p-6">
      @csrf
      @error('owner')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
      <x-ui.form-input label="Business name" name="name" :value="old('name')" required autocomplete="organization" placeholder="e.g. Wanjiku Crafts" />
      <x-ui.form-input as="select" label="What kind of business?" name="type" required>
        @foreach ($types as $key => $label)
          <option value="{{ $key }}" @selected(old('type') === $key)>{{ $label }}</option>
        @endforeach
      </x-ui.form-input>
      <p class="text-xs text-app-muted">Next you add its registration details and documents (Business settings). Sharet checks them before the business wallet can move money.</p>
      @include('onboarding.partials.submit', ['text' => 'Add business'])
    </form>
  @endif
</div>
@endsection
