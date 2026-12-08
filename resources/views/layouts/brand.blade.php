<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#0EA5E9">
    <title>@yield('title') · Inventaire</title>
    <meta name="description" content="@yield('description')">
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <style>
        /* Inventaire brand: sky #0EA5E9 (app primary) on slate neutrals. Self-contained: no external fonts or scripts. */
        :root {
            --brand: #0EA5E9; --brand-ink: #0369A1; --brand-soft: #E0F2FE;
            --ink: #0F172A; --muted: #475569; --faint: #64748B;
            --line: #E2E8F0; --bg: #F4F6FA; --card: #FFFFFF;
            --ok: #15803D; --ok-soft: #DCFCE7;
            --radius: 14px;
        }
        * { box-sizing: border-box; }
        html, body { margin: 0; }
        body {
            min-height: 100vh; display: flex; flex-direction: column;
            background: var(--bg); color: var(--ink);
            font: 16px/1.6 ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        a { color: var(--brand-ink); }
        .top { padding: 20px 24px; }
        .brand { display: inline-flex; align-items: center; gap: 10px; font-weight: 650; letter-spacing: -.01em; color: var(--ink); text-decoration: none; }
        .brand svg { width: 28px; height: 28px; }
        main { flex: 1; display: flex; align-items: center; justify-content: center; padding: 24px; }
        footer { padding: 20px 24px; font-size: 13px; color: var(--faint); text-align: center; }
        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            min-height: 44px; padding: 0 20px; border-radius: 10px; border: 1px solid transparent;
            font: inherit; font-size: 15px; font-weight: 600; cursor: pointer; text-decoration: none;
            transition: background-color .15s ease, border-color .15s ease, transform .15s ease;
        }
        .btn:active { transform: translateY(1px); }
        .btn-primary { background: var(--brand-ink); color: #fff; }
        .btn-primary:hover { background: #075985; }
        .btn-ghost { background: var(--card); color: var(--ink); border-color: var(--line); }
        .btn-ghost:hover { border-color: #CBD5E1; }
        :focus-visible { outline: 3px solid var(--brand); outline-offset: 2px; border-radius: 6px; }
        .rise { animation: rise .5s cubic-bezier(.2,.7,.2,1) both; }
        @keyframes rise { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation: none !important; transition: none !important; } }
        @yield('styles')
    </style>
</head>
<body>
    <header class="top">
        <span class="brand">
            <svg viewBox="0 0 32 32" aria-hidden="true" fill="none">
                <rect x="1" y="1" width="30" height="30" rx="8" fill="#0EA5E9"/>
                <path d="M9 13l7-4 7 4v8l-7 4-7-4v-8z" stroke="#fff" stroke-width="2" stroke-linejoin="round"/>
                <path d="M9 13l7 4 7-4M16 17v8" stroke="#fff" stroke-width="2" stroke-linejoin="round"/>
            </svg>
            Inventaire
        </span>
    </header>
    <main>
        @yield('content')
    </main>
    <footer>&copy; {{ date('Y') }} Inventaire</footer>
    @yield('scripts')
</body>
</html>
