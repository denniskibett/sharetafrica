{{-- Unsubscribe from greeting emails (App\Http\Controllers\EmailUnsubscribeController). --}}
@extends('layouts.auth')
@section('title', $done ? 'You are unsubscribed' : 'Unsubscribe')
@section('icon')<x-heroicon-o-envelope class="h-7 w-7" />@endsection
@section('heading', $done ? 'You are unsubscribed' : 'Stop greeting emails?')
@section('lede', $done ? 'We will not send you greetings again. Receipts, codes and other emails about your account still come.' : 'We will stop sending you greetings. Receipts, codes and other emails about your account still come.')

@section('content')
@unless ($done)
  <form method="POST" action="{{ $action }}" data-turbo="false">
    <button type="submit" class="h-12 w-full rounded-full bg-gray-900 text-[15px] font-semibold text-white hover:bg-gray-800">Unsubscribe</button>
  </form>
@endunless
@endsection
