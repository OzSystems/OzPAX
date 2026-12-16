<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">

        <title>@yield('title') &mdash; Console &mdash; {{ config('app.name', 'OzPAX') }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">

        <style>
            :root {
                --ink: #073657; --text: #2c5975; --muted: #5a7d94; --rule: #d3e6f3; --tint: #eef7fd; --card: #ffffff;
                --bg: #f4f9fd; --accent: #0a6cb8; --sky: #1ea7ff; --good: #177245; --warn: #a15c07; --bad: #b42318;
                --sans: 'Instrument Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
                --mono: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
                color-scheme: light;
            }
            * { box-sizing: border-box; }
            body { margin: 0; background: var(--bg); color: var(--text); font: 400 15px/1.5 var(--sans); -webkit-font-smoothing: antialiased; }
            a { color: var(--accent); }
            :focus-visible { outline: 2px solid var(--sky); outline-offset: 3px; border-radius: 4px; }
            .wrap { max-width: 1280px; margin: 0 auto; padding: 0 24px; }

            header.top { background: radial-gradient(circle at 15% 0%, #eaf7ff 0%, #cdeeff 30%, #8fd3ff 65%, #4fb3f0 100%); color: var(--ink); }
            .bar-top { display: flex; align-items: center; gap: 24px; height: 60px; }
            .brand { display: inline-flex; align-items: center; gap: 10px; font: 700 19px/1 var(--sans); text-decoration: none; color: var(--ink); }
            .brand span { color: var(--accent); }
            .brand .mark { width: 30px; height: 30px; border-radius: 9px; background: linear-gradient(135deg, #1ea7ff, #0a6cb8); display: grid; place-items: center; }
            .brand .mark svg { width: 17px; height: 17px; fill: #fff; }
            .links { display: flex; gap: 4px; margin-left: auto; font-size: 14px; font-weight: 600; }
            .links a { text-decoration: none; padding: 6px 12px; border-radius: 999px; color: #14547f; }
            .links a:hover { background: rgba(255, 255, 255, .5); }
            .links a.active { background: rgba(255, 255, 255, .8); color: var(--ink); }
            .intro { padding: 18px 0 24px; }
            .intro h1 { margin: 0; font-size: clamp(26px, 3.4vw, 38px); line-height: 1.1; letter-spacing: -.02em; color: var(--ink); }
            .intro p { margin: 6px 0 0; color: #14547f; }
            .crumbs { font-size: 13.5px; font-weight: 600; margin-bottom: 6px; }
            .crumbs a { color: #14547f; }

            main { padding: 24px 0 64px; }
            h2 { margin: 32px 0 10px; font-size: 18px; color: var(--ink); }
            h2:first-child { margin-top: 0; }
            .card { background: var(--card); border: 1px solid var(--rule); border-radius: 12px; padding: 14px 16px; }
            .muted { color: var(--muted); }
            .mono { font-family: var(--mono); font-size: 13px; }
            .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 10px; }
            .stat .label { font-size: 12.5px; font-weight: 600; color: var(--muted); }
            .stat .value { font-size: 20px; font-weight: 700; color: var(--ink); }

            form.search { display: flex; flex-wrap: wrap; gap: 8px; align-items: end; }
            form.search label { display: grid; gap: 2px; font-size: 12.5px; font-weight: 600; color: var(--muted); }
            input[type=text] { font: inherit; padding: 7px 10px; border: 1px solid var(--rule); border-radius: 8px; min-width: 150px; background: #fff; color: var(--ink); }
            button { font: 600 14px var(--sans); padding: 8px 14px; border-radius: 8px; border: 0; background: var(--accent); color: #fff; cursor: pointer; }

            .table-scroll { overflow-x: auto; }
            table { width: 100%; border-collapse: collapse; background: var(--card); border: 1px solid var(--rule); border-radius: 12px; overflow: hidden; font-size: 14px; }
            th { text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .05em; color: var(--muted); background: var(--tint); padding: 8px 10px; white-space: nowrap; }
            td { padding: 8px 10px; border-top: 1px solid var(--rule); vertical-align: top; }
            td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
            tr.this td { background: #f2faff; }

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
            ol.timeline li.decision-none::before, ol.timeline li.decision-other::before { background: #b8cad6; }
            ol.timeline .when { font-size: 12.5px; color: var(--muted); font-variant-numeric: tabular-nums; }
            ol.timeline .what { color: var(--ink); }
            ol.timeline li.decision-none .what, ol.timeline li.decision-other .what { color: var(--text); }
            details summary { cursor: pointer; color: var(--accent); font-size: 13px; }
            .empty { padding: 18px; text-align: center; color: var(--muted); }

            .dev { margin-bottom: 12px; display: flex; flex-wrap: wrap; align-items: center; gap: 10px 12px; background: var(--card); border: 1px dashed var(--rule); border-radius: 12px; padding: 12px 16px; }
            .dev-label { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; font-weight: 700; color: var(--muted); margin-right: 4px; }
            .dev form { margin: 0; }
            .btn { display: inline-flex; align-items: center; padding: 7px 14px; border-radius: 999px; background: var(--accent); color: #fff; text-decoration: none; font-size: 14px; font-weight: 600; }
            .btn:hover { background: var(--ink); }
            button.btn { border: 0; font-family: inherit; cursor: pointer; }
            button.btn:disabled { opacity: .6; cursor: progress; }
            .btn.danger { background: #B3261E; }
            .btn.danger:hover { background: #7f1b15; }
        </style>
    </head>
    <body>
        @include('partials.flash')

        <header class="top">
            <div class="wrap">
                <div class="bar-top">
                    <a class="brand" href="{{ route('welcome') }}">
                        <span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M22 16.5v-2l-8.5-5V4a1.5 1.5 0 0 0-3 0v5.5L2 14.5v2l8.5-2.6V19l-2.5 1.9V22l3.5-1 3.5 1v-1.1L12.5 19v-5.1z"/></svg></span>
                        Oz<span>PAX</span>
                    </a>
                    <nav class="links" aria-label="Site">
                        <a href="{{ route('live') }}">Live map</a>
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
