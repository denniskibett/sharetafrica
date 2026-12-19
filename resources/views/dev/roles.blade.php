<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Switch role (local only)</title>
<style>body{font:15px system-ui;margin:0;background:#f6f7f9;color:#111}main{max-width:560px;margin:0 auto;padding:24px 16px}h1{font-size:20px}h2{font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:#667;margin:22px 0 8px}a.r{display:flex;justify-content:space-between;gap:8px;padding:12px 14px;margin-bottom:6px;background:#fff;border:1px solid #e3e5ea;border-radius:12px;color:#111;text-decoration:none;min-height:24px}small{color:#778}.warn{background:#fff3cd;border-radius:10px;padding:10px 12px;font-size:13px}</style></head><body><main>
<h1>Switch role</h1><p class="warn">Local only. Signs you in as a seeded test user without a password. Run <code>php artisan dev:seed-roles</code> first.</p>
@foreach ($groups as $group => $rows)
<h2>{{ $group }}</h2>
@foreach ($rows as $r)
@if ($r['user'])<a class="r" href="{{ route('dev.login-as', $r['email']) }}"><span>{{ $r['label'] }}</span><small>{{ $r['email'] }}</small></a>
@else<div class="r" style="opacity:.5"><span>{{ $r['label'] }}</span><small>not seeded</small></div>@endif
@endforeach
@endforeach
</main></body></html>
