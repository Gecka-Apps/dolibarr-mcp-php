<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>@yield('title') - {{ config('app.name') }}</title>

    {{-- Same theme preference as the administration interface. --}}
    <script>
        (function () {
            try {
                var theme = window.localStorage.getItem('dolibarr-mcp.theme');
                if (theme === 'light' || theme === 'dark') {
                    document.documentElement.dataset.theme = theme;
                }
            } catch (e) {}
        })();
    </script>

    <style>
        :root {
            --background: #f2f4f3;
            --surface: #ffffff;
            --surface-variant: #e3e8e7;
            --border: #d5dcdb;
            --text: #1b2120;
            --muted: #3d4947;
            --primary: #1d5c63;
            --on-primary: #ffffff;
            --warning: #8f5f00;
        }

        @media (prefers-color-scheme: dark) {
            :root:not([data-theme="light"]) {
                --background: #0f1516;
                --surface: #161e20;
                --surface-variant: #26302f;
                --border: #2f3a39;
                --text: #e2e7e6;
                --muted: #c0cac8;
                --primary: #7cc4cb;
                --on-primary: #00363b;
                --warning: #e8b85c;
            }
        }

        :root[data-theme="dark"] {
            --background: #0f1516;
            --surface: #161e20;
            --surface-variant: #26302f;
            --border: #2f3a39;
            --text: #e2e7e6;
            --muted: #c0cac8;
            --primary: #7cc4cb;
            --on-primary: #00363b;
            --warning: #e8b85c;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            background: var(--background);
            color: var(--text);
            font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }

        .bar { display: flex; align-items: center; gap: .625rem; padding: 1.25rem 1.5rem; }
        .mark { display: inline-grid; place-items: center; width: 30px; height: 30px; border-radius: 8px; background: var(--primary); color: var(--on-primary); }
        .mark svg { width: 18px; height: 18px; fill: currentColor; }
        .name { font-weight: 650; }

        main { display: flex; justify-content: center; padding: 4vh 1rem 3rem; }
        .card { width: 100%; max-width: 440px; padding: 2rem; background: var(--surface); border: 1px solid var(--border); border-radius: 12px; }
        .icon { width: 44px; height: 44px; fill: var(--primary); display: block; margin: 0 auto 1rem; }
        .icon.warning { fill: var(--warning); }
        h1 { margin: 0 0 .5rem; font-size: 1.375rem; font-weight: 600; text-align: center; }
        p { margin: 0 0 1rem; }
        .muted { color: var(--muted); }
        .center { text-align: center; }
        .small { font-size: .8125rem; overflow-wrap: anywhere; }
        .panel { margin: 1.25rem 0; padding: .875rem 1rem; border-radius: 8px; background: var(--surface-variant); }
        .panel p { margin: 0; }
        .panel p + p { margin-top: .125rem; }
        .host { font-size: 1.0625rem; overflow-wrap: anywhere; }
        ul { margin: .25rem 0 0; padding-left: 1.25rem; }

        .actions { display: flex; gap: .75rem; margin-top: 1.5rem; }
        .actions form { flex: 1; margin: 0; }
        button { width: 100%; height: 44px; border-radius: 10px; font: inherit; font-weight: 600; cursor: pointer; }
        button:disabled { opacity: .6; cursor: progress; }
        .primary { border: 0; background: var(--primary); color: var(--on-primary); }
        .secondary { border: 1px solid var(--border); background: transparent; color: var(--text); }
        button:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
        .switch { margin-top: .5rem; }
        .link { width: auto; height: auto; padding: 0; border: 0; background: none; color: var(--primary); font-size: .8125rem; text-decoration: underline; }
    </style>
</head>
<body>
    <header class="bar">
        <span class="mark" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="M21.4 7.5C22.2 8.3 22.2 9.6 21.4 10.3L18.6 13.1L10.8 5.3L13.6 2.5C14.4 1.7 15.7 1.7 16.4 2.5L18.2 4.3L21.2 1.3L22.6 2.7L19.6 5.7L21.4 7.5M15.6 13.3L14.2 11.9L11.4 14.7L9.3 12.6L12.1 9.8L10.7 8.4L7.9 11.2L6.4 9.8L3.6 12.6C2.8 13.4 2.8 14.7 3.6 15.4L5.4 17.2L1.4 21.2L2.8 22.6L6.8 18.6L8.6 20.4C9.4 21.2 10.7 21.2 11.4 20.4L14.2 17.6L12.8 16.2L15.6 13.3Z"/></svg>
        </span>
        <span class="name">{{ config('app.name') }}</span>
    </header>

    <main>
        <section class="card">
            @yield('content')
        </section>
    </main>

    @stack('scripts')
</body>
</html>
