@if (\App\Support\DevLogin::enabled())
<a href="{{ route('dev.roles') }}" style="position:fixed;left:8px;bottom:8px;z-index:99999;background:#111;color:#fff;font:600 12px system-ui;padding:8px 12px;border-radius:999px;text-decoration:none;opacity:.85">Switch role</a>
@endif
