{{-- Dashboard layout. Staff get the admin dashboard; customers (personal, merchant, business, developer) get the
     Sharet app look: bundled fonts (Inter Tight text, Outfit numbers), lime accents, light paper or near-black
     (the same toggle as staff), a top bar instead of a sidebar, and a phone tab bar. --}}
@php $customer = \App\Support\DashboardNav::isCustomer(auth()->user()); @endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title', \Illuminate\Support\Str::headline(request()->segment(1) ?? 'Dashboard')) · {{ SystemHelper::appName() }}</title>

    {{-- Dynamic Meta --}}
    @if(SystemHelper::metaDescription())
        <meta name="description" content="{{ SystemHelper::metaDescription() }}">
    @endif

    @if(SystemHelper::metaKeywords())
        <meta name="keywords" content="{{ SystemHelper::metaKeywords() }}">
    @endif

    {{-- Favicon: the Sharet mark --}}
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" href="{{ SystemHelper::faviconUrl() }}">
    <link rel="apple-touch-icon" href="{{ asset('images/logo/apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0A0A0C" media="(prefers-color-scheme: dark)">

    {{-- Light/dark before first paint: saved choice, else the device setting (no white flash on dark phones) --}}
    <script>
        (function () {
            var saved = null;
            try { saved = JSON.parse(localStorage.getItem('darkMode')); } catch (e) {}
            var dark = saved === null ? ({!! $customer ? 'false' : "window.matchMedia('(prefers-color-scheme: dark)').matches" !!}) : saved; // the customer app starts light (Revolut-style); dark stays one tap away
            document.documentElement.classList.toggle('dark', dark);
        })();
    </script>
    <style>[x-cloak]{display:none!important}</style>

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Boldonse&family=Geist+Mono:wght@400;500&display=swap">

    {{-- Pages change in place (Turbo): never show a stale copy of a page while the fresh one loads --}}
    <meta name="turbo-cache-control" content="no-preview">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- Instant page changes: the browser fetches a link's page when you hover it (Chrome/Edge; others ignore) --}}
    <script type="speculationrules">{"prefetch":[{"where":{"and":[{"href_matches":"/*"},{"not":{"href_matches":["/logout","/t","/*\\?*","/admin/emails/*"]}},{"not":{"selector_matches":"[data-no-prefetch], [target=_blank]"}}]},"eagerness":"moderate"}]}</script>



    <style>    
        :root {
            --primary-color: {{ SystemHelper::primaryColor() }};
            --secondary-color: {{ SystemHelper::secondaryColor() }};
            
            /* RGB values for opacity support */
            --primary-rgb: {{ implode(',', sscanf(SystemHelper::primaryColor(), "#%02x%02x%02x")) }};
            --secondary-rgb: {{ implode(',', sscanf(SystemHelper::secondaryColor(), "#%02x%02x%02x")) }};
            
            /* Opacity variants using rgba */
            --primary-10: rgba(var(--primary-rgb), 0.1);
            --primary-20: rgba(var(--primary-rgb), 0.2);
            --primary-30: rgba(var(--primary-rgb), 0.3);
            --primary-40: rgba(var(--primary-rgb), 0.4);
            --primary-50: rgba(var(--primary-rgb), 0.5);
            --primary-60: rgba(var(--primary-rgb), 0.6);
            --primary-70: rgba(var(--primary-rgb), 0.7);
            --primary-80: rgba(var(--primary-rgb), 0.8);
            --primary-90: rgba(var(--primary-rgb), 0.9);
            
            --secondary-10: rgba(var(--secondary-rgb), 0.1);
            --secondary-20: rgba(var(--secondary-rgb), 0.2);
            --secondary-30: rgba(var(--secondary-rgb), 0.3);
            --secondary-40: rgba(var(--secondary-rgb), 0.4);
            --secondary-50: rgba(var(--secondary-rgb), 0.5);
            --secondary-60: rgba(var(--secondary-rgb), 0.6);
            --secondary-70: rgba(var(--secondary-rgb), 0.7);
            --secondary-80: rgba(var(--secondary-rgb), 0.8);
            --secondary-90: rgba(var(--secondary-rgb), 0.9);
            
            /* Background variations */
            --bg-primary-light: rgba(var(--primary-rgb), 0.1);  /* 10% */
            --bg-primary-soft: rgba(var(--primary-rgb), 0.15);  /* 15% */
            --bg-primary-medium: rgba(var(--primary-rgb), 0.2); /* 20% */
            
            /* Hover states - darken by adjusting RGB */
            --primary-hover: rgba(var(--primary-rgb), 0.9);
            --secondary-hover: rgba(var(--secondary-rgb), 0.9);
            --primary-dark: rgba(var(--primary-rgb), 0.8);
            
            /* ===== NEW STATUS COLORS (ADDED) ===== */
            /* Success colors (green) */
            --success-color: #10b981;
            --success-rgb: 16, 185, 129;
            --success-50: rgba(var(--success-rgb), 0.1);   /* 10% - for bg-success-50 */
            --success-100: rgba(var(--success-rgb), 0.2);  /* 20% */
            --success-200: rgba(var(--success-rgb), 0.3);  /* 30% */
            --success-300: rgba(var(--success-rgb), 0.4);  /* 40% */
            --success-400: rgba(var(--success-rgb), 0.5);  /* 50% */
            --success-500: var(--success-color);           /* 100% - solid color */
            --success-600: #059669;                         /* darker green for text-success-600 */
            
            /* Error colors (red) */
            --error-color: #ef4444;
            --error-rgb: 239, 68, 68;
            --error-50: rgba(var(--error-rgb), 0.1);       /* 10% - for bg-error-50 */
            --error-100: rgba(var(--error-rgb), 0.2);       /* 20% */
            --error-200: rgba(var(--error-rgb), 0.3);       /* 30% */
            --error-300: rgba(var(--error-rgb), 0.4);       /* 40% */
            --error-400: rgba(var(--error-rgb), 0.5);       /* 50% */
            --error-500: var(--error-color);                /* 100% - solid color */
            --error-600: #dc2626;                            /* darker red for text-error-600 */
            
            /* Warning colors (orange/amber) */
            --warning-color: #f59e0b;
            --warning-rgb: 245, 158, 11;
            --warning-50: rgba(var(--warning-rgb), 0.1);    /* 10% - for bg-warning-50 */
            --warning-100: rgba(var(--warning-rgb), 0.2);    /* 20% */
            --warning-200: rgba(var(--warning-rgb), 0.3);    /* 30% */
            --warning-300: rgba(var(--warning-rgb), 0.4);    /* 40% */
            --warning-400: rgba(var(--warning-rgb), 0.5);    /* 50% */
            --warning-500: var(--warning-color);             /* 100% - solid color */
            --warning-600: #d97706;                           /* darker orange for text-warning-600 */
        }

        /* ===== ORIGINAL PRIMARY/SECONDARY CLASSES (KEPT INTACT) ===== */
        /* Primary color utility classes */
        /* The brand primary is lime: anything sitting on it uses near-black text, never white */
        .bg-primary, .bg-primary.text-white { background-color: var(--primary-color); color: #0A0A0C; }
        .bg-primary-10 { background-color: var(--primary-10); }
        .bg-primary-20 { background-color: var(--primary-20); }
        .bg-primary-30 { background-color: var(--primary-30); }
        .bg-primary-40 { background-color: var(--primary-40); }
        .bg-primary-50 { background-color: var(--primary-50); }
        .bg-primary-60 { background-color: var(--primary-60); }
        .bg-primary-70 { background-color: var(--primary-70); }
        .bg-primary-80 { background-color: var(--primary-80); }
        .bg-primary-90 { background-color: var(--primary-90); }
        
        .bg-primary-light { background-color: var(--bg-primary-light); }
        .bg-primary-soft { background-color: var(--bg-primary-soft); }
        .bg-primary-medium { background-color: var(--bg-primary-medium); }
        
        .text-primary { color: var(--primary-color); }
        .text-primary-10 { color: var(--primary-10); }
        .text-primary-20 { color: var(--primary-20); }
        .text-primary-30 { color: var(--primary-30); }
        .text-primary-40 { color: var(--primary-40); }
        .text-primary-50 { color: var(--primary-50); }
        .text-primary-60 { color: var(--primary-60); }
        .text-primary-70 { color: var(--primary-70); }
        .text-primary-80 { color: var(--primary-80); }
        .text-primary-90 { color: var(--primary-90); }
        
        .border-primary { border-color: var(--primary-color); }
        .border-primary-10 { border-color: var(--primary-10); }
        .border-primary-20 { border-color: var(--primary-20); }
        .border-primary-30 { border-color: var(--primary-30); }
        .border-primary-40 { border-color: var(--primary-40); }
        .border-primary-50 { border-color: var(--primary-50); }
        .border-primary-60 { border-color: var(--primary-60); }
        .border-primary-70 { border-color: var(--primary-70); }
        .border-primary-80 { border-color: var(--primary-80); }
        .border-primary-90 { border-color: var(--primary-90); }

        /* Secondary color utility classes */
        .bg-secondary { background-color: var(--secondary-color); }
        .bg-secondary-10 { background-color: var(--secondary-10); }
        .bg-secondary-20 { background-color: var(--secondary-20); }
        .bg-secondary-30 { background-color: var(--secondary-30); }
        .bg-secondary-40 { background-color: var(--secondary-40); }
        .bg-secondary-50 { background-color: var(--secondary-50); }
        .bg-secondary-60 { background-color: var(--secondary-60); }
        .bg-secondary-70 { background-color: var(--secondary-70); }
        .bg-secondary-80 { background-color: var(--secondary-80); }
        .bg-secondary-90 { background-color: var(--secondary-90); }
        
        .text-secondary { color: var(--secondary-color); }
        .text-secondary-10 { color: var(--secondary-10); }
        .text-secondary-20 { color: var(--secondary-20); }
        .text-secondary-30 { color: var(--secondary-30); }
        .text-secondary-40 { color: var(--secondary-40); }
        .text-secondary-50 { color: var(--secondary-50); }
        .text-secondary-60 { color: var(--secondary-60); }
        .text-secondary-70 { color: var(--secondary-70); }
        .text-secondary-80 { color: var(--secondary-80); }
        .text-secondary-90 { color: var(--secondary-90); }
        
        .border-secondary { border-color: var(--secondary-color); }
        .border-secondary-10 { border-color: var(--secondary-10); }
        .border-secondary-20 { border-color: var(--secondary-20); }
        .border-secondary-30 { border-color: var(--secondary-30); }
        .border-secondary-40 { border-color: var(--secondary-40); }
        .border-secondary-50 { border-color: var(--secondary-50); }
        .border-secondary-60 { border-color: var(--secondary-60); }
        .border-secondary-70 { border-color: var(--secondary-70); }
        .border-secondary-80 { border-color: var(--secondary-80); }
        .border-secondary-90 { border-color: var(--secondary-90); }

        /* Hover classes */
        .hover\:bg-primary:hover { background-color: var(--primary-color); filter: brightness(0.95); }
        .hover\:bg-primary-10:hover { background-color: var(--primary-10); }
        .hover\:bg-primary-20:hover { background-color: var(--primary-20); }
        .hover\:bg-primary-30:hover { background-color: var(--primary-30); }
        .hover\:bg-primary-40:hover { background-color: var(--primary-40); }
        .hover\:bg-primary-50:hover { background-color: var(--primary-50); }
        .hover\:bg-primary-60:hover { background-color: var(--primary-60); }
        .hover\:bg-primary-70:hover { background-color: var(--primary-70); }
        .hover\:bg-primary-80:hover { background-color: var(--primary-80); }
        .hover\:bg-primary-90:hover { background-color: var(--primary-90); }
        
        .hover\:text-primary:hover { color: var(--primary-color); }
        .hover\:border-primary:hover { border-color: var(--primary-color); }
        
        .hover\:bg-secondary:hover { background-color: var(--secondary-color); filter: brightness(0.95); }
        .hover\:text-secondary:hover { color: var(--secondary-color); }
        .hover\:border-secondary:hover { border-color: var(--secondary-color); }
        
        /* Button variations */
        .btn-primary {
            background-color: var(--primary-color);
            color: #0A0A0C;
            transition: all 0.2s ease;
        }
        .btn-primary:hover {
            background-color: var(--primary-90);
            filter: brightness(0.95);
        }
        .btn-primary:active {
            background-color: var(--primary-80);
        }
        
        .btn-secondary {
            background-color: var(--secondary-color);
            color: white;
            transition: all 0.2s ease;
        }
        .btn-secondary:hover {
            background-color: var(--secondary-90);
            filter: brightness(0.95);
        }
        
        .btn-outline-primary {
            border: 1px solid var(--primary-color);
            color: var(--primary-color);
            background-color: transparent;
            transition: all 0.2s ease;
        }
        .btn-outline-primary:hover {
            background-color: var(--primary-10);
            border-color: var(--primary-80);
        }
        
        .btn-outline-secondary {
            border: 1px solid var(--secondary-color);
            color: var(--secondary-color);
            background-color: transparent;
            transition: all 0.2s ease;
        }
        .btn-outline-secondary:hover {
            background-color: var(--secondary-10);
            border-color: var(--secondary-80);
        }
        
        /* Link styles */
        .link-primary {
            color: var(--primary-color);
            transition: color 0.2s ease;
        }
        .link-primary:hover {
            color: var(--primary-80);
        }
        
        /* Badge/Pill styles */
        .badge-primary {
            background-color: var(--bg-primary-soft);
            color: var(--primary-color);
            border: 1px solid var(--primary-20);
        }
        
        .badge-secondary {
            background-color: var(--secondary-10);
            color: var(--secondary-color);
            border: 1px solid var(--secondary-20);
        }
        
        /* Focus ring utilities */
        .focus-ring-primary:focus {
            outline: none;
            ring: 2px solid var(--primary-50);
        }
        
        /* Gradient utilities */
        .bg-gradient-primary {
            background: linear-gradient(135deg, var(--primary-color), var(--primary-70));
        }
        
        .bg-gradient-secondary {
            background: linear-gradient(135deg, var(--secondary-color), var(--secondary-70));
        }
        
        /* ===== NEW STATUS CLASSES (ADDED) ===== */
        /* Success classes */
        .bg-success-50 { background-color: var(--success-50); }
        .text-success-600 { color: var(--success-600); }
        
        /* Error classes */
        .bg-error-50 { background-color: var(--error-50); }
        .text-error-600 { color: var(--error-600); }
        
        /* Warning classes */
        .bg-warning-50 { background-color: var(--warning-50); }
        .text-warning-600 { color: var(--warning-600); }
        
        /* Dark mode status classes */
        .dark .bg-success-500\/15 { background-color: rgba(var(--success-rgb), 0.15); }
        .dark .text-success-500 { color: var(--success-500); }
        
        .dark .bg-error-500\/15 { background-color: rgba(var(--error-rgb), 0.15); }
        .dark .text-error-500 { color: var(--error-500); }
        
        .dark .bg-warning-500\/15 { background-color: rgba(var(--warning-rgb), 0.15); }
        .dark .text-orange-400 { color: #fb923c; } /* Keeping original orange-400 for dark mode warning */
    </style>

</head>

@if ($customer)
<body class="sharet-app bg-app-bg text-app-ink antialiased"
      x-data="{ darkMode: document.documentElement.classList.contains('dark'), sidebarToggle: false }"
      x-init="$watch('darkMode', v => { document.documentElement.classList.toggle('dark', v); localStorage.setItem('darkMode', JSON.stringify(v)) })">
<a href="#main" class="sr-only z-[100003] rounded-lg bg-app-lime px-4 py-2 text-sm font-semibold text-[#050507] focus:not-sr-only focus:fixed focus:left-4 focus:top-4">Skip to content</a>
{{-- Canvas "Dashboard · Customer web": ink sidebar from tablet width up, light top bar, content beside it; phones get the tab bar --}}
<div class="md:flex">
@include('partials.customer.sidebar')
<div class="min-w-0 flex-1">
@include('partials.customer.topbar')
<main id="main" tabindex="-1">
    <div class="mx-auto w-full max-w-[1400px] px-4 pb-28 pt-5 md:px-6 md:pb-12 md:pt-6 2xl:px-8">
        @yield('content')
        {{ $slot ?? '' }}
    </div>
</main>
</div>
</div>
@include('partials.customer.tabbar')
@include('pay.partials.detail')
@else
{{-- sidebarToggle: from tablet width up the sidebar is a column beside the content (true = collapsed to icons; tablets
     start collapsed, the choice is remembered on desktop). On phones it is a drawer (true = open).
     Content width: one standard width for every page; it grows when the sidebar is collapsed. --}}
{{-- Staff share the customer app's Sharet UI theme (sharet-app): one look for every role --}}
<body class="sharet-app sharet-staff bg-app-bg text-app-ink antialiased"
      x-data="{
          darkMode: document.documentElement.classList.contains('dark'),
          collapsed: $persist(false).as('sidebarCollapsed'),
          sidebarToggle: false,
      }"
      x-init="
          sidebarToggle = window.innerWidth >= 768 && (collapsed || window.innerWidth < 1024);
          $watch('sidebarToggle', v => { if (window.innerWidth >= 1024) collapsed = v });
          $watch('darkMode', v => { document.documentElement.classList.toggle('dark', v); localStorage.setItem('darkMode', JSON.stringify(v)) });
      ">

<a href="#main" class="sr-only z-[100003] rounded-lg bg-gray-900 px-4 py-2 text-sm font-medium text-white focus:not-sr-only focus:fixed focus:left-4 focus:top-4">Skip to content</a>

<div class="flex h-screen overflow-hidden">
    @include('partials.sidebar')

    <div class="relative flex min-w-0 flex-1 flex-col overflow-y-auto overflow-x-hidden">
        @include('partials.header')

        <main id="main" class="flex-1" tabindex="-1">
            {{-- Full width on every screen: the content fills what the sidebar leaves, collapsed or not --}}
            <div class="w-full p-4 md:p-6 2xl:p-8">
                @if (($staffKyc ?? null) && ! request()->routeIs('profile.*'))
                  <a href="{{ route('profile.edit') }}#verification" class="mb-4 block rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                    {{ $staffKyc === 'locked' ? 'Staff pages are closed until your own account is verified.' : 'Staff are verified like customers: verify your account (ID and selfies) by '.\Illuminate\Support\Carbon::parse(config('kyc.staff_from'))->format('j M').', or staff pages close until you do.' }}
                    <span class="font-medium underline">Verify now</span>
                  </a>
                @endif
                @yield('content')
                {{ $slot ?? '' }}
            </div>
        </main>
    </div>
</div>

@endif

@include('partials.modal.alert-modal')

{{-- Toasts from sharet.toast() / sharet.send() --}}
<div x-data="{ toasts: [] }"
     @toast.window="const t = { id: Date.now() + Math.random(), ...$event.detail }; toasts.push(t); setTimeout(() => toasts = toasts.filter(x => x.id !== t.id), 4500)"
     class="pointer-events-none fixed bottom-24 right-4 z-[100000] md:bottom-4 flex w-[min(380px,calc(100vw-2rem))] flex-col gap-2" aria-live="polite">
    <template x-for="t in toasts" :key="t.id">
        <div x-transition class="pointer-events-auto flex items-start gap-3 rounded-xl border px-4 py-3 text-sm shadow-lg"
             :class="t.type === 'error'
                ? 'border-red-200 bg-red-50 text-red-800 dark:border-red-500/30 dark:bg-red-950 dark:text-red-200'
                : 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-950 dark:text-emerald-200'">
            <span x-text="t.message"></span>
        </div>
    </template>
</div>
@stack('scripts')

@include('dev.switcher')
</body>
</html>
