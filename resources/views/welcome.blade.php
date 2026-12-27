@php
    $live = $stats['live'];
    $flights = $stats['flights'];
    $pax = $stats['passengers'];
    $pilots = $stats['pilots'];
    $peakDay = max(1, max(array_column($stats['days'], 'flights')));
    $peakAirport = max(1, $stats['airports'][0]['movements'] ?? 1);
    $n = fn ($v) => number_format((int) $v);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>OzPax &mdash; Passengers for VATSIM in VATPAC</title>
        <meta name="description" content="OzPax is a passenger emulator for the VATSIM network in VATPAC airspace: individual passengers, planning real journeys and boarding real pilots' flights.">
        @include('partials.brand-head')

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">

        {{-- The opening (public/js/intro.js): at most once in 6 hours per browser, at the top of the page, and never for
             anyone who asked their device for less motion. Decided here, before anything is drawn, so the page doesn't
             flash up first; if the script isn't there soon the page shows without it. --}}
        <script>
            (function (root) {
                try {
                    var now = Date.now(), since = now - Number(localStorage.getItem('ozpax_intro')), wait = 6 * 60 * 60 * 1000;
                    if (location.hash || matchMedia('(prefers-reduced-motion: reduce)').matches || (since >= 0 && wait > since)) return;
                    localStorage.setItem('ozpax_intro', now);
                } catch (e) { return; } // can't remember it was shown, so it isn't
                root.classList.add('intro');
                setTimeout(function () { root.classList.contains('intro-on') || root.classList.remove('intro'); }, 4000);
            })(document.documentElement);
        </script>
        <script type="module" src="{{ asset('js/intro.js') }}?v={{ filemtime(public_path('js/intro.js')) }}"></script>

        <style>
            :root {
                --navy: #060A13;
                --navy-2: #0D1424;
                --navy-3: #121B2F;
                --paper: #EEF2FB;
                --text: #B9C2D6;
                --muted: #8590A8;
                --coral: #FF8A5B;
                --edge: rgba(238, 242, 251, 0.10);
                --rule: rgba(238, 242, 251, 0.06);
                color-scheme: dark;
            }

            * { box-sizing: border-box; }

            body {
                margin: 0;
                min-height: 100vh;
                font-family: 'Instrument Sans', ui-sans-serif, system-ui, sans-serif;
                color: var(--text);
                background: var(--navy);
                overflow-x: hidden;
                -webkit-font-smoothing: antialiased;
            }

            a { color: var(--paper); }
            :focus-visible { outline: 2px solid var(--coral); outline-offset: 3px; border-radius: 4px; }

            /* Two soft glows, the colours of the mark's two arcs */
            .glow, .glow i { position: fixed; inset: 0; z-index: 0; pointer-events: none; }
            .glow i:first-child { background: radial-gradient(ellipse 55% 45% at 50% 0%, rgba(238, 242, 251, 0.07), transparent 70%); }
            .glow i:last-child { background: radial-gradient(ellipse 60% 50% at 50% 100%, rgba(255, 138, 91, 0.10), transparent 70%); }

            /* While the opening plays: the page waits unseen below the bar */
            .intro .hero > *, .intro main > section, .intro footer { opacity: 0; pointer-events: none; }
            .intro-hall { position: fixed; inset: 0; z-index: 0; width: 100%; height: 100%; pointer-events: none; }
            .lockup .brand-mark { overflow: visible; }

            .wrap { position: relative; z-index: 1; width: 100%; max-width: 72rem; margin: 0 auto; padding: 0 1.5rem; }

            /* Top bar: the brand, the maps, and signing in */
            header.top { position: relative; z-index: 2; }
            .bar { display: flex; align-items: center; gap: 1.5rem; height: 4.25rem; }
            .brand { display: inline-flex; align-items: center; gap: 0.6rem; font-weight: 600; font-size: 1.15rem; letter-spacing: -0.02em; color: var(--paper); text-decoration: none; }
            .brand .brand-mark { width: 1.9rem; height: 1.9rem; }
            .links { display: flex; gap: 0.25rem; margin-left: auto; font-size: 0.875rem; font-weight: 600; flex-wrap: wrap; justify-content: flex-end; }
            .links a { text-decoration: none; padding: 0.4rem 0.8rem; border-radius: 999px; color: var(--text); }
            .links a:hover, .links a.active { background: rgba(238, 242, 251, 0.08); color: var(--paper); }
            .links .sep { width: 1px; margin: 0.3rem 0.35rem; background: var(--edge); }

            /* Hero */
            .hero { text-align: center; padding: 4.5rem 0 3rem; }
            .badge {
                display: inline-flex; align-items: center; gap: 0.55rem;
                padding: 0.4rem 0.95rem; border-radius: 999px;
                background: rgba(238, 242, 251, 0.05); border: 1px solid var(--edge);
                font-size: 0.8rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--paper);
                margin-bottom: 2.25rem;
            }
            .badge .dot { width: 8px; height: 8px; border-radius: 50%; background: var(--coral); box-shadow: 0 0 0 4px rgba(255, 138, 91, 0.22); animation: pulse 2.4s ease-in-out infinite; }
            @keyframes pulse { 50% { box-shadow: 0 0 0 7px rgba(255, 138, 91, 0.08); } }
            .lockup { display: inline-flex; align-items: center; gap: clamp(0.9rem, 2.2vw, 1.5rem); margin: 0 0 1.25rem; }
            .lockup .brand-mark { width: clamp(4rem, 9vw, 6rem); height: clamp(4rem, 9vw, 6rem); }
            h1 { font-size: clamp(3rem, 8vw, 5.5rem); line-height: 1; font-weight: 600; margin: 0; letter-spacing: -0.035em; color: var(--paper); }
            .tagline { font-size: clamp(1.05rem, 2vw, 1.35rem); font-weight: 500; color: var(--paper); max-width: 44rem; margin: 0.75rem auto 1.25rem; }
            .description { font-size: 1rem; line-height: 1.65; max-width: 40rem; margin: 0 auto 2rem; }
            .cta { display: flex; gap: 0.75rem; justify-content: center; flex-wrap: wrap; }
            .btn { display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.75rem 1.35rem; border-radius: 999px; font-weight: 600; font-size: 0.95rem; text-decoration: none; border: 1px solid var(--edge); color: var(--paper); background: rgba(238, 242, 251, 0.04); }
            .btn:hover { background: rgba(238, 242, 251, 0.09); }
            .btn.primary { background: var(--coral); border-color: var(--coral); color: var(--navy); }
            .btn.primary:hover { background: #FFA27D; }

            /* Sections */
            section { padding: 1.5rem 0; }
            .eyebrow { font-size: 0.75rem; font-weight: 700; letter-spacing: 0.1em; text-transform: uppercase; color: var(--muted); margin: 0 0 0.85rem; display: flex; align-items: center; gap: 0.6rem; }
            .eyebrow .live { color: var(--coral); }
            .eyebrow .when { margin-left: auto; font-weight: 600; letter-spacing: 0.02em; text-transform: none; }
            .card { background: var(--navy-2); border: 1px solid var(--edge); border-radius: 1rem; }

            /* Right now: four tiles in one strip */
            .now { display: grid; grid-template-columns: repeat(4, 1fr); }
            .now .tile { padding: 1.25rem 1.4rem; }
            .now .tile + .tile { border-left: 1px solid var(--rule); }
            .tile .value { font-size: clamp(1.75rem, 3.4vw, 2.4rem); font-weight: 650; letter-spacing: -0.03em; line-height: 1.05; color: var(--paper); font-variant-numeric: tabular-nums; }
            .tile .label { font-size: 0.85rem; font-weight: 600; color: var(--text); margin-top: 0.3rem; }
            .tile .sub { font-size: 0.8rem; color: var(--muted); margin-top: 0.15rem; }

            /* Flights, passengers, pilots */
            .trio { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1.25rem; }
            .stat { padding: 1.5rem 1.4rem 1.25rem; }
            .stat .head { display: flex; align-items: center; gap: 0.65rem; margin-bottom: 1.1rem; }
            .stat .icon { width: 2.25rem; height: 2.25rem; border-radius: 0.65rem; background: rgba(255, 138, 91, 0.12); display: flex; align-items: center; justify-content: center; }
            .stat .icon svg { width: 1.2rem; height: 1.2rem; fill: var(--coral); }
            .stat h2 { margin: 0; font-size: 1rem; font-weight: 600; color: var(--paper); }
            .stat .big { font-size: clamp(2rem, 4vw, 2.75rem); font-weight: 650; letter-spacing: -0.035em; line-height: 1; color: var(--paper); font-variant-numeric: tabular-nums; }
            .stat .big-label { font-size: 0.875rem; color: var(--muted); margin: 0.35rem 0 1.1rem; }
            .rows { border-top: 1px solid var(--rule); margin: 0; }
            .rows div { display: flex; justify-content: space-between; gap: 1rem; padding: 0.55rem 0; border-bottom: 1px solid var(--rule); font-size: 0.9rem; }
            .rows div:last-child { border-bottom: 0; padding-bottom: 0; }
            .rows dt { color: var(--muted); }
            .rows dd { margin: 0; color: var(--paper); font-weight: 600; font-variant-numeric: tabular-nums; text-align: right; }
            .mono { font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace; font-size: 0.85em; letter-spacing: 0; }

            /* The last 14 days, and the week's busiest airports */
            .duo { display: grid; grid-template-columns: 3fr 2fr; gap: 1.25rem; }
            .panel { padding: 1.4rem; }
            .panel h3 { margin: 0 0 0.2rem; font-size: 1rem; font-weight: 600; color: var(--paper); }
            .panel .note { margin: 0 0 1.25rem; font-size: 0.85rem; color: var(--muted); }

            .chart { display: grid; grid-template-columns: repeat({{ count($stats['days']) }}, 1fr); gap: 2px; align-items: end; height: 10rem; border-bottom: 1px solid var(--edge); }
            .chart .day { position: relative; height: 100%; display: flex; align-items: flex-end; justify-content: center; }
            .chart .bar { width: min(70%, 1.5rem); min-height: 2px; background: var(--coral); border-radius: 4px 4px 0 0; opacity: 0.85; }
            .chart .day.today .bar { opacity: 0.45; }
            .chart .day:hover .bar, .chart .day:focus-visible .bar { opacity: 1; }
            .chart .tip {
                position: absolute; bottom: calc(100% + 6px); left: 50%; transform: translateX(-50%);
                white-space: nowrap; pointer-events: none; opacity: 0; transition: opacity .12s;
                background: var(--navy-3); border: 1px solid var(--edge); border-radius: 0.5rem; padding: 0.3rem 0.55rem;
                font-size: 0.78rem; color: var(--paper); font-variant-numeric: tabular-nums; z-index: 2;
            }
            .chart .day:first-child .tip { left: 0; transform: none; }
            .chart .day:last-child .tip { left: auto; right: 0; transform: none; }
            .chart .day:hover .tip, .chart .day:focus-visible .tip { opacity: 1; }
            .chart-axis { display: flex; justify-content: space-between; margin-top: 0.45rem; font-size: 0.75rem; color: var(--muted); }

            .airports { list-style: none; margin: 0; padding: 0; display: grid; gap: 0.7rem; }
            .airports li { display: grid; grid-template-columns: 3.25rem 1fr auto; align-items: center; gap: 0.75rem; font-size: 0.9rem; }
            .airports .code { color: var(--paper); font-weight: 600; }
            .airports .track { position: relative; height: 1.9rem; border-radius: 0.5rem; background: rgba(238, 242, 251, 0.03); overflow: hidden; }
            .airports .fill { position: absolute; inset: 0 auto 0 0; border-radius: 0.5rem; background: rgba(255, 138, 91, 0.22); }
            .airports .name { position: relative; display: block; padding: 0 0.6rem; line-height: 1.9rem; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            .airports .num { color: var(--paper); font-weight: 600; font-variant-numeric: tabular-nums; }
            .empty { color: var(--muted); font-size: 0.9rem; }

            /* How it works */
            .features { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1.25rem; }
            .feature { padding: 1.5rem 1.25rem; }
            .feature .icon { width: 2.25rem; height: 2.25rem; border-radius: 0.65rem; background: rgba(255, 138, 91, 0.12); display: flex; align-items: center; justify-content: center; margin-bottom: 0.9rem; }
            .feature .icon svg { width: 1.2rem; height: 1.2rem; fill: var(--coral); }
            .feature h3 { font-size: 1rem; font-weight: 600; margin: 0 0 0.4rem; color: var(--paper); }
            .feature p { font-size: 0.875rem; line-height: 1.5; margin: 0; }

            footer { position: relative; z-index: 1; text-align: center; padding: 3rem 1.5rem 2.5rem; font-size: 0.8rem; color: var(--muted); line-height: 1.7; }
            footer a { text-decoration: none; }
            footer a:hover { color: var(--coral); }

            @media (max-width: 900px) {
                .trio, .features { grid-template-columns: 1fr; }
                .duo { grid-template-columns: 1fr; }
                .now { grid-template-columns: repeat(2, 1fr); }
                .now .tile:nth-child(3) { border-left: 0; }
                .now .tile:nth-child(n+3) { border-top: 1px solid var(--rule); }
            }

            @media (max-width: 640px) {
                .links .sep { display: none; }
                .hero { padding: 3rem 0 2rem; }
            }

            @media (prefers-reduced-motion: reduce) {
                .badge .dot { animation: none; }
            }
            /* On a phone, the logo alone leaves room for the links, as on the maps */
            .links a { white-space: nowrap; }
            @media (max-width: 480px) {
                .brand { font-size: 0; gap: 0; }
                .links { flex-wrap: wrap; justify-content: flex-end; }
                .bar { gap: 0.5rem; }
                .links a { padding-inline: 0.5rem; }
            }
        </style>
    </head>
    <body>
        @include('partials.flash')
        <div class="glow" aria-hidden="true"><i></i><i></i></div>

        <header class="top">
            <div class="wrap bar">
                <a class="brand" href="{{ route('welcome') }}" aria-current="page">
                    @include('partials.brand-mark', ['on' => 'dark'])
                    OzPax
                </a>
                <nav class="links" aria-label="Site">
                    <a href="{{ route('live') }}">Live Map</a>
                    <a href="{{ route('stats') }}">Network Stats</a>
                    <span class="sep" aria-hidden="true"></span>
                    @include('partials.account-links')
                </nav>
            </div>
        </header>

        <main class="wrap">
            <div class="hero">
                <div><div class="badge"><span class="dot"></span> Live on VATSIM &middot; {{ $n($live['flights']) }} {{ \Illuminate\Support\Str::plural('flight', $live['flights']) }} tracked now</div></div>

                <div class="lockup">
                    @include('partials.brand-mark', ['on' => 'dark'])
                    <h1>OzPax</h1>
                </div>

                <p class="tagline">A passenger emulator for the VATSIM network in VATSIM Australia Pacific (VATPAC) airspace.</p>

                <p class="description">
                    OzPax watches network traffic in Australian and Oceania airspace and turns it into a living population of
                    individual passengers &mdash; each one planning a realistic journey, connecting through airports the network
                    actually flies to, and boarding real pilots' aircraft to get where they need to go.
                </p>

                <div class="cta">
                    <a class="btn primary" href="{{ route('live') }}">Open the live map &rarr;</a>
                    @auth
                        <a class="btn" href="{{ route('dashboard') }}">My dashboard</a>
                    @else
                        <a class="btn" href="{{ route('auth.sso.login') }}">Log in to see your stats</a>
                    @endauth
                </div>
            </div>

            <section aria-labelledby="now-heading">
                <p class="eyebrow" id="now-heading"><span class="live" aria-hidden="true">&#9679;</span> Right now <span class="when">updated {{ $stats['generated_at']->format('H:i') }}Z</span></p>
                <div class="card now">
                    <div class="tile">
                        <div class="value">{{ $n($live['flights']) }}</div>
                        <div class="label">Flights tracked</div>
                        <div class="sub">{{ $n($live['airborne']) }} in the air &middot; {{ $n($live['pilots']) }} {{ \Illuminate\Support\Str::plural('pilot', $live['pilots']) }}</div>
                    </div>
                    <div class="tile">
                        <div class="value">{{ $n($live['waiting']) }}</div>
                        <div class="label">Passengers waiting</div>
                        <div class="sub">at airports across VATPAC</div>
                    </div>
                    <div class="tile">
                        <div class="value">{{ $n($live['on_board']) }}</div>
                        <div class="label">Passengers on board</div>
                        <div class="sub">on pilots' flights right now</div>
                    </div>
                    <div class="tile">
                        <div class="value">{{ $n($pax['completed']) }}</div>
                        <div class="label">Journeys completed</div>
                        <div class="sub">{{ $pax['success'] !== null ? $pax['success'].'% of finished trips got there' : 'reached their destination' }}</div>
                    </div>
                </div>
            </section>

            <section aria-label="Flights, passengers and pilots">
                <div class="trio">
                    <article class="card stat">
                        <div class="head">
                            <div class="icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2c.8 0 1.4 1 1.4 2.4v5.9l8.6 4.6v2.2l-8.6-2.6-.3 5.4 2.6 1.9V23L12 22.1 8.3 23v-1.2l2.6-1.9-.3-5.4L2 17.1v-2.2l8.6-4.6V4.4C10.6 3 11.2 2 12 2z"/></svg></div>
                            <h2>Flights</h2>
                        </div>
                        <div class="big">{{ $n($flights['total']) }}</div>
                        <div class="big-label">flights recorded in VATPAC</div>
                        @include('partials.home-periods', ['figures' => $flights])
                    </article>

                    <article class="card stat">
                        <div class="head">
                            <div class="icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9zm0 2c-4.4 0-8 2.2-8 5v2h16v-2c0-2.8-3.6-5-8-5z"/></svg></div>
                            <h2>Passengers</h2>
                        </div>
                        <div class="big">{{ $n($pax['total']) }}</div>
                        <div class="big-label">passengers given a journey</div>
                        @include('partials.home-periods', ['figures' => $pax])
                    </article>

                    <article class="card stat">
                        <div class="head">
                            <div class="icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2 3 6v5c0 5.3 3.8 10.2 9 11 5.2-.8 9-5.7 9-11V6l-9-4zm0 5.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zm0 6.5c2.3 0 4.5 1 5 2.6-1.2 1.6-3 2.8-5 3.2-2-.4-3.8-1.6-5-3.2.5-1.6 2.7-2.6 5-2.6z"/></svg></div>
                            <h2>Pilots</h2>
                        </div>
                        <div class="big">{{ $n($pilots['total']) }}</div>
                        <div class="big-label">pilots have flown with OzPax</div>
                        @include('partials.home-periods', ['figures' => $pilots])
                    </article>
                </div>
            </section>

            <section aria-label="Recent traffic">
                <div class="duo">
                    <div class="card panel">
                        <h3>Flights each day</h3>
                        <p class="note">The last {{ count($stats['days']) }} days, UTC &middot; today so far is fainter</p>
                        <div class="chart" role="img" aria-label="Flights each day: {{ collect($stats['days'])->map(fn ($d) => $d['date']->format('j M').' '.$d['flights'])->implode(', ') }}">
                            @foreach ($stats['days'] as $day)
                                <div class="day {{ $loop->last ? 'today' : '' }}" tabindex="0">
                                    <span class="bar" style="height: {{ round($day['flights'] / $peakDay * 100, 1) }}%"></span>
                                    <span class="tip">{{ $day['date']->format('D j M') }} &middot; {{ $n($day['flights']) }} {{ \Illuminate\Support\Str::plural('flight', $day['flights']) }}{{ $loop->last ? ' so far' : '' }}</span>
                                </div>
                            @endforeach
                        </div>
                        <div class="chart-axis" aria-hidden="true">
                            <span>{{ $stats['days'][0]['date']->format('j M') }}</span>
                            <span>Peak {{ $n($peakDay) }} a day</span>
                            <span>Today</span>
                        </div>
                    </div>

                    <div class="card panel">
                        <h3>Busiest airports this week</h3>
                        <p class="note">Departures and arrivals over the last 7 days</p>
                        @if ($stats['airports'] === [])
                            <p class="empty">No flights recorded this week yet.</p>
                        @else
                            <ol class="airports">
                                @foreach ($stats['airports'] as $airport)
                                    <li>
                                        <span class="code mono">{{ $airport['icao'] }}</span>
                                        <span class="track" title="{{ $airport['name'] }}: {{ $n($airport['movements']) }} movements">
                                            <span class="fill" style="width: {{ round($airport['movements'] / $peakAirport * 100, 1) }}%"></span>
                                            <span class="name">{{ $airport['name'] }}</span>
                                        </span>
                                        <span class="num">{{ $n($airport['movements']) }}</span>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </div>
                </div>
            </section>

            <section aria-labelledby="how-heading">
                <p class="eyebrow" id="how-heading">How it works</p>
                <div class="features">
                    <div class="card feature">
                        <div class="icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24"><path d="M12 2a5 5 0 0 1 5 5v3.5l4 2.5v2l-4-1v3l2 1.5V20l-4-1-4 1v-1.5l2-1.5v-3l-4 1v-2l4-2.5V7a5 5 0 0 1 5-5z"/></svg>
                        </div>
                        <h3>Individual passengers</h3>
                        <p>Every PAX is its own traveller with an origin, a destination, and a plan &mdash; not a generic statistic.</p>
                    </div>
                    <div class="card feature">
                        <div class="icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 1 18 0 9 9 0 0 1-18 0zm9-7v7l5 3"/></svg>
                        </div>
                        <h3>Driven by real traffic</h3>
                        <p>Itineraries are built from flights previously flown on the network, so routings stay realistic to what happens on VATSIM.</p>
                    </div>
                    <div class="card feature">
                        <div class="icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24"><path d="M12 21s-7-5.6-7-11a7 7 0 0 1 14 0c0 5.4-7 11-7 11zm0-8a3 3 0 1 0 0-6 3 3 0 0 0 0 6z"/></svg>
                        </div>
                        <h3>Live network maps</h3>
                        <p>Watch passengers gather at airports and follow live flights carrying them across the map.</p>
                    </div>
                </div>
            </section>
        </main>

        @include('layouts.footer')
    </body>
</html>
