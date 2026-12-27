<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">

        <title>@yield('title') &mdash; Console &mdash; OzPax</title>

        @include('partials.brand-head')

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">

        <style>
            :root {
                --ink: #0A0F1C; --text: #3A4458; --muted: #6B7489; --rule: #E1E6F0; --tint: #F1F4FA; --card: #ffffff;
                --bg: #F5F7FB; --accent: #D4430C; --sky: #FF8A5B; --good: #177245; --warn: #a15c07; --bad: #b42318;
                --navy: #060A13; --paper: #EEF2FB;
                --sans: 'Instrument Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
                --mono: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
                color-scheme: light;
            }
            * { box-sizing: border-box; }
            body { margin: 0; background: var(--bg); color: var(--text); font: 400 15px/1.5 var(--sans); -webkit-font-smoothing: antialiased; }
            a { color: var(--accent); }
            :focus-visible { outline: 2px solid var(--sky); outline-offset: 3px; border-radius: 4px; }
            .wrap { max-width: 1280px; margin: 0 auto; padding: 0 24px; }

            header.top { background: radial-gradient(ellipse 70% 120% at 15% 0%, rgba(238, 242, 251, .07), transparent 60%), radial-gradient(ellipse 50% 90% at 100% 100%, rgba(255, 138, 91, .10), transparent 60%), var(--navy); color: var(--paper); }
            .bar-top { display: flex; align-items: center; gap: 24px; height: 60px; }
            .brand { display: inline-flex; align-items: center; gap: 10px; font: 600 19px/1 var(--sans); letter-spacing: -.02em; text-decoration: none; color: var(--paper); }
            .brand .brand-mark { width: 30px; height: 30px; }
            .links { display: flex; gap: 4px; margin-left: auto; font-size: 14px; font-weight: 600; }
            .links a { text-decoration: none; padding: 6px 12px; border-radius: 999px; color: #C7CEDD; }
            .links a:hover { background: rgba(238, 242, 251, .08); color: var(--paper); }
            .links a.active { background: rgba(238, 242, 251, .12); color: var(--paper); }
            .intro { padding: 18px 0 24px; }
            .intro h1 { margin: 0; font-size: clamp(26px, 3.4vw, 38px); line-height: 1.1; letter-spacing: -.02em; color: var(--paper); }
            .intro p { margin: 6px 0 0; color: #B9C2D6; }
            .crumbs { font-size: 13.5px; font-weight: 600; margin-bottom: 6px; }
            .crumbs a { color: #C7CEDD; }

            main { padding: 24px 0 64px; }
            h2 { margin: 32px 0 10px; font-size: 18px; color: var(--ink); }
            h2:first-child { margin-top: 0; }
            h3 { margin: 22px 0 8px; font-size: 15px; color: var(--ink); }
            .countdown-routes td { vertical-align: top; }
            .card { background: var(--card); border: 1px solid var(--rule); border-radius: 12px; padding: 14px 16px; }
            .muted { color: var(--muted); }
            .mono { font-family: var(--mono); font-size: 13px; }
            .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 10px; }
            .stat .label { font-size: 12.5px; font-weight: 600; color: var(--muted); }
            .stat .value { font-size: 20px; font-weight: 700; color: var(--ink); }

            form.search { display: flex; flex-wrap: wrap; gap: 8px; align-items: end; }
            form.search label { display: grid; gap: 2px; font-size: 12.5px; font-weight: 600; color: var(--muted); }
            input[type=text], form.search select { font: inherit; padding: 7px 10px; border: 1px solid var(--rule); border-radius: 8px; min-width: 150px; background: #fff; color: var(--ink); }
            button { font: 600 14px var(--sans); padding: 8px 14px; border-radius: 8px; border: 0; background: var(--ink); color: #fff; cursor: pointer; }
            button:hover { background: var(--accent); }

            .table-scroll { overflow-x: auto; }
            table { width: 100%; border-collapse: collapse; background: var(--card); border: 1px solid var(--rule); border-radius: 12px; overflow: hidden; font-size: 14px; }
            th { text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .05em; color: var(--muted); background: var(--tint); padding: 8px 10px; white-space: nowrap; }
            td { padding: 8px 10px; border-top: 1px solid var(--rule); vertical-align: top; }
            td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
            tr.this td { background: #FFF4EF; }

            .pill { display: inline-block; padding: 1px 9px; border-radius: 999px; font-size: 12px; font-weight: 700; white-space: nowrap; background: var(--tint); color: var(--accent); }
            .pill.good { background: #e3f6eb; color: var(--good); }
            .pill.warn { background: #fdf1de; color: var(--warn); }
            .pill.bad { background: #fde8e6; color: var(--bad); }
            .pill.quiet { background: #eef2f5; color: var(--muted); }

            ol.timeline { list-style: none; margin: 0; padding: 0; border-left: 2px solid var(--rule); }
            ol.timeline li { position: relative; padding: 6px 0 10px 18px; }
            ol.timeline li::before { content: ''; position: absolute; left: -7px; top: 12px; width: 12px; height: 12px; border-radius: 50%; background: var(--muted); border: 2px solid var(--bg); }
            ol.timeline li.generated::before, ol.timeline li.landed::before { background: var(--accent); }
            ol.timeline li.decision-boarded::before, ol.timeline li.boarded::before { background: var(--good); }
            ol.timeline li.decision-noseat::before, ol.timeline li.returned::before { background: var(--warn); }
            ol.timeline li.stranded::before { background: var(--bad); }
            ol.timeline li.decision-none::before, ol.timeline li.decision-other::before { background: #C5CBD6; }
            ol.timeline .when { font-size: 12.5px; color: var(--muted); font-variant-numeric: tabular-nums; }
            ol.timeline .what { color: var(--ink); }
            ol.timeline li.decision-none .what, ol.timeline li.decision-other .what { color: var(--text); }
            details summary { cursor: pointer; color: var(--accent); font-size: 13px; }
            .empty { padding: 18px; text-align: center; color: var(--muted); }

            .dev { margin-bottom: 12px; display: flex; flex-wrap: wrap; align-items: center; gap: 10px 12px; background: var(--card); border: 1px dashed var(--rule); border-radius: 12px; padding: 12px 16px; }
            .dev-label { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; font-weight: 700; color: var(--muted); margin-right: 4px; }
            .dev form { margin: 0; }
            .btn { display: inline-flex; align-items: center; padding: 7px 14px; border-radius: 999px; background: var(--ink); color: #fff; text-decoration: none; font-size: 14px; font-weight: 600; }
            .btn:hover { background: var(--accent); }
            button.btn { border: 0; font-family: inherit; cursor: pointer; }
            button.btn:disabled { opacity: .6; cursor: progress; }
            .btn.danger { background: #B3261E; }
            .btn.danger:hover { background: #7f1b15; }
            /* On a phone, the logo alone leaves room for the links, as on the maps */
            .links a { white-space: nowrap; }
            @media (max-width: 480px) {
                .brand { font-size: 0; gap: 0; }
                .links { flex-wrap: wrap; justify-content: flex-end; }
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
                        <a href="{{ route('live') }}">Live Map</a>
                        <a href="{{ route('stats') }}">Network Stats</a>
                        @include('partials.account-links')
                    </nav>
                </div>
                <div class="intro">
                    @hasSection('crumbs')
                        <div class="crumbs"><a href="{{ route('console.index') }}">Console</a> / @yield('crumbs')</div>
                    @endif
                    <h1>@yield('heading')</h1>
                    @hasSection('lede')
                        <p>@yield('lede')</p>
                    @endif
                </div>
            </div>
        </header>

        <main class="wrap">
            @yield('content')
        </main>
    </body>
</html>
