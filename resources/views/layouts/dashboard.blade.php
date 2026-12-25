<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">

        <title>@yield('title') &mdash; OzPax</title>

        @include('partials.brand-head')

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">

        <style>
            :root {
                --ink: #0A0F1C; --text: #3A4458; --muted: #6B7489; --rule: #E1E6F0; --tint: #F1F4FA; --card: #ffffff;
                --bg: #F5F7FB; --accent: #D4430C; --sky: #FF8A5B; --good: #177245;
                --navy: #060A13; --paper: #EEF2FB;
                --sans: 'Instrument Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
                --measure: 1180px;
                color-scheme: light;
            }
            * { box-sizing: border-box; }
            body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; background: var(--bg); color: var(--text); font: 400 16px/1.55 var(--sans); -webkit-font-smoothing: antialiased; }
            main { flex: 1; width: 100%; }
            a { color: inherit; }
            :focus-visible { outline: 2px solid var(--sky); outline-offset: 3px; border-radius: 4px; }
            .wrap { width: 100%; max-width: var(--measure); margin: 0 auto; padding-inline: max(24px, env(safe-area-inset-left, 0px)); }

            /* The welcome page's sky, as a band across the top */
            .top { background: radial-gradient(ellipse 70% 120% at 15% 0%, rgba(238, 242, 251, .07), transparent 60%), radial-gradient(ellipse 50% 90% at 100% 100%, rgba(255, 138, 91, .10), transparent 60%), var(--navy); color: var(--paper); }
            .bar-top { display: flex; align-items: center; gap: 24px; height: 64px; }
            .brand { display: inline-flex; align-items: center; gap: 10px; font: 600 20px/1 var(--sans); letter-spacing: -.02em; text-decoration: none; color: var(--paper); }
            .brand .brand-mark { width: 32px; height: 32px; }
            .links { display: flex; align-items: center; gap: 4px; margin-left: auto; font-size: 14.5px; font-weight: 600; }
            .links a { text-decoration: none; padding: 6px 12px; border-radius: 999px; color: #C7CEDD; }
            .links a:hover { background: rgba(238, 242, 251, .08); color: var(--paper); }
            .links a.active { background: rgba(238, 242, 251, .12); color: var(--paper); }
            .intro { padding: 22px 0 0; }
            .intro h1 { margin: 0; font-size: clamp(32px, 4.4vw, 50px); line-height: 1.05; letter-spacing: -.03em; font-weight: 600; color: var(--paper); }
            .intro p { margin: 10px 0 0; font-size: 17px; color: #B9C2D6; max-width: 46em; }
            .chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 22px; }
            .chip { padding: 5px 14px; border-radius: 999px; background: rgba(238, 242, 251, .06); border: 1px solid rgba(238, 242, 251, .14); text-decoration: none; font-size: 14px; font-weight: 600; color: #DDE3F0; }
            .chip:hover { background: rgba(238, 242, 251, .12); }
            .chip[aria-current] { background: var(--sky); border-color: var(--sky); color: var(--navy); }

            /* The dashboard's own pages, as tabs along the bottom of the band */
            .tabs { display: flex; gap: 4px; margin-top: 26px; overflow-x: auto; scrollbar-width: none; }
            .tabs a { padding: 10px 16px; border-radius: 10px 10px 0 0; text-decoration: none; font-size: 15px; font-weight: 600; color: #B9C2D6; white-space: nowrap; }
            .tabs a:hover { color: var(--paper); background: rgba(238, 242, 251, .06); }
            .tabs a[aria-current] { background: var(--bg); color: var(--ink); }

            h2 { margin: 44px 0 0; font-size: 22px; letter-spacing: -.02em; font-weight: 700; color: var(--ink); }
            .sub { margin: 4px 0 0; color: var(--muted); font-size: 15px; }
            .cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(165px, 1fr)); gap: 12px; margin-top: 16px; }
            .card { background: var(--card); border: 1px solid var(--rule); border-radius: 12px; padding: 14px 16px; }
            .card.hero { background: linear-gradient(135deg, #0D1424, #1B2540); border-color: transparent; color: #fff; }
            .card-label { font-size: 13.5px; color: var(--muted); font-weight: 600; }
            .card.hero .card-label { color: rgba(255, 255, 255, .85); }
            .card-value { margin-top: 4px; font: 700 27px/1.1 var(--sans); letter-spacing: -.02em; color: var(--ink); font-variant-numeric: tabular-nums; }
            .card.hero .card-value { color: #fff; }
            .card-value small { font-size: 15px; font-weight: 500; color: var(--muted); margin-left: 3px; }
            .card-value.small { font-size: 19px; }
            .card-note { margin-top: 3px; font-size: 13px; color: var(--muted); }
            .card.hero .card-note { color: rgba(255, 255, 255, .85); }

            .live { margin-top: 28px; display: grid; gap: 10px; }
            .live-item { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; background: var(--card); border: 1px solid var(--sky); border-radius: 12px; padding: 12px 16px; }
            .pulse { width: 10px; height: 10px; border-radius: 50%; background: var(--good); box-shadow: 0 0 0 4px rgba(23, 114, 69, .2); }
            .live-cs { font-weight: 700; color: var(--ink); }
            .live-item .meta { color: var(--muted); font-size: 14.5px; }
            .live-item .pax { margin-left: auto; font-weight: 700; color: var(--accent); }

            .table-wrap { margin-top: 16px; overflow-x: auto; border: 1px solid var(--rule); border-radius: 12px; background: var(--card); }
            table { width: 100%; border-collapse: collapse; font-size: 14.5px; }
            th, td { padding: 10px 14px; text-align: left; vertical-align: top; border-bottom: 1px solid var(--rule); }
            th { font-size: 12px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); font-weight: 700; white-space: nowrap; background: var(--tint); }
            tr:last-child td { border-bottom: 0; }
            td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
            td small { display: block; color: var(--muted); font-size: 12.5px; }
            .cs { font-weight: 700; color: var(--ink); }

            .empty-state { margin-top: 36px; background: var(--card); border: 1px solid var(--rule); border-radius: 16px; padding: 28px; max-width: 760px; }
            .empty-state h2 { margin-top: 0; }
            .empty-state ol { margin: 12px 0 0; padding-left: 20px; }
            .empty-state li { margin-top: 6px; }

            footer { margin-top: 56px; border-top: 1px solid var(--rule); padding: 28px 0 34px; font-size: 13.5px; color: var(--muted); text-align: center; }
            footer a { color: var(--accent); text-decoration: none; }
            footer a:hover { text-decoration: underline; }
            @media (max-width: 640px) {
                .bar-top { gap: 12px; }
                .links a { padding: 6px 8px; }
                .live-item .pax { margin-left: 0; }
            }
        </style>
        @stack('head')
    </head>
    <body>
        @include('partials.flash')

        <header class="top">
            <div class="wrap">
                <div class="bar-top">
                    <a class="brand" href="{{ route('welcome') }}">
                        @include('partials.brand-mark', ['on' => 'dark'])
                        OzPax
                    </a>
                    <nav class="links" aria-label="Site">
                        <a href="{{ route('live') }}">Live map</a>
                        <a href="{{ route('stats') }}" @if (request()->routeIs('stats')) class="active" aria-current="page" @endif>Stats</a>
                        @include('partials.account-links')
                    </nav>
                </div>

                <div class="intro">
                    <h1>@yield('heading')</h1>
                    @hasSection('lede')
                        <p>@yield('lede')</p>
                    @endif
                    @yield('intro')
                </div>

                {{-- The dashboard's tabs; a page of its own (the stats) sets its own --}}
                @hasSection('tabs')
                    @yield('tabs')
                @else
                    <nav class="tabs" aria-label="Dashboard">
                        @foreach (\App\Http\Controllers\DashboardController::PAGES as $route => $label)
                            <a href="{{ route($route) }}" @if (request()->routeIs($route)) aria-current="page" @endif>{{ $label }}</a>
                        @endforeach
                    </nav>
                @endif
            </div>
        </header>

        <main class="wrap">
            @yield('content')
        </main>

        <footer>
            &copy; Joshua Micallef, {{ date('Y') }} &middot; OzPax{{ ($version = \App\Support\SiteVersion::current()) ? " v{$version}" : '' }}, an <a href="https://ozsystems.org">OzSystems</a> project &middot; <a href="{{ route('credits') }}">Credits</a>
        </footer>
    </body>
</html>
