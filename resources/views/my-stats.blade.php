<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">

        <title>My stats &mdash; {{ config('app.name', 'OzPAX') }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">

        <style>
            :root {
                --ink: #073657; --text: #2c5975; --muted: #5a7d94; --rule: #d3e6f3; --tint: #eef7fd; --card: #ffffff;
                --bg: #f4f9fd; --accent: #0a6cb8; --sky: #1ea7ff; --good: #177245;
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
            .top { background: radial-gradient(circle at 15% 0%, #eaf7ff 0%, #cdeeff 30%, #8fd3ff 65%, #4fb3f0 100%); color: var(--ink); }
            .bar-top { display: flex; align-items: center; gap: 24px; height: 64px; }
            .brand { display: inline-flex; align-items: center; gap: 10px; font: 700 20px/1 var(--sans); letter-spacing: -.02em; text-decoration: none; color: var(--ink); }
            .brand span { color: var(--accent); }
            .brand .mark { width: 32px; height: 32px; border-radius: 9px; background: linear-gradient(135deg, #1ea7ff, #0a6cb8); display: grid; place-items: center; }
            .brand .mark svg { width: 18px; height: 18px; fill: #fff; }
            .links { display: flex; gap: 4px; margin-left: auto; font-size: 14.5px; font-weight: 600; }
            .links a { text-decoration: none; padding: 6px 12px; border-radius: 999px; color: #14547f; }
            .links a:hover { background: rgba(255, 255, 255, .5); }
            .links a.active { background: rgba(255, 255, 255, .8); color: var(--ink); }
            .intro { padding: 28px 0 34px; }
            .intro h1 { margin: 0; font-size: clamp(32px, 4.4vw, 50px); line-height: 1.05; letter-spacing: -.03em; font-weight: 700; }
            .intro p { margin: 10px 0 0; font-size: 17px; color: #14547f; max-width: 46em; }
            .chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 22px; }
            .chip { padding: 5px 14px; border-radius: 999px; background: rgba(255, 255, 255, .55); border: 1px solid rgba(12, 42, 67, .12); text-decoration: none; font-size: 14px; font-weight: 600; color: #14547f; }
            .chip:hover { background: rgba(255, 255, 255, .8); }
            .chip[aria-current] { background: var(--ink); border-color: var(--ink); color: #fff; }

            .live { margin-top: 28px; display: grid; gap: 10px; }
            .live-item { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; background: var(--card); border: 1px solid var(--sky); border-radius: 12px; padding: 12px 16px; }
            .pulse { width: 10px; height: 10px; border-radius: 50%; background: var(--good); box-shadow: 0 0 0 4px rgba(23, 114, 69, .2); }
            .live-cs { font-weight: 700; color: var(--ink); }
            .live-item .meta { color: var(--muted); font-size: 14.5px; }
            .live-item .pax { margin-left: auto; font-weight: 700; color: var(--accent); }

            h2 { margin: 44px 0 0; font-size: 22px; letter-spacing: -.02em; font-weight: 700; color: var(--ink); }
            .sub { margin: 4px 0 0; color: var(--muted); font-size: 15px; }
            .cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(165px, 1fr)); gap: 12px; margin-top: 16px; }
            .card { background: var(--card); border: 1px solid var(--rule); border-radius: 12px; padding: 14px 16px; }
            .card.hero { background: linear-gradient(135deg, #1ea7ff, #0a6cb8); border-color: transparent; color: #fff; }
            .card-label { font-size: 13.5px; color: var(--muted); font-weight: 600; }
            .card.hero .card-label { color: rgba(255, 255, 255, .85); }
            .card-value { margin-top: 4px; font: 700 27px/1.1 var(--sans); letter-spacing: -.02em; color: var(--ink); font-variant-numeric: tabular-nums; }
            .card.hero .card-value { color: #fff; }
            .card-value small { font-size: 15px; font-weight: 500; color: var(--muted); margin-left: 3px; }
            .card-value.small { font-size: 19px; }
            .card-note { margin-top: 3px; font-size: 13px; color: var(--muted); }
            .card.hero .card-note { color: rgba(255, 255, 255, .85); }

            .chart { margin-top: 16px; background: var(--card); border: 1px solid var(--rule); border-radius: 12px; padding: 30px 16px 10px; }
            .cols { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 2px; height: 180px; align-items: end; border-bottom: 1px solid var(--rule); }
            .col { position: relative; height: 100%; display: flex; align-items: flex-end; justify-content: center; outline-offset: -2px; }
            .col-bar { width: min(32px, 72%); height: var(--h); min-height: 2px; background: var(--accent); border-radius: 4px 4px 0 0; }
            .col.empty .col-bar { background: var(--rule); }
            .col:hover .col-bar, .col:focus-visible .col-bar { background: var(--sky); }
            .col-label { position: absolute; bottom: calc(var(--h) + 4px); font: 600 12px var(--sans); color: var(--text); font-variant-numeric: tabular-nums; white-space: nowrap; }
            .tip { position: absolute; bottom: calc(var(--h) + 24px); left: 50%; transform: translateX(-50%); z-index: 2; background: var(--ink); color: #fff; padding: 5px 9px; border-radius: 6px; font-size: 12.5px; white-space: nowrap; opacity: 0; pointer-events: none; transition: opacity .12s; }
            .col:hover .tip, .col:focus-visible .tip { opacity: 1; }
            .months { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 2px; margin-top: 6px; font-size: 12px; color: var(--muted); text-align: center; }
            .months .now { color: var(--ink); font-weight: 700; }

            .grid3 { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 0 32px; }
            .rows { margin-top: 16px; display: grid; gap: 10px; }
            .row { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr) auto; gap: 12px; align-items: center; font-size: 15px; }
            .row-name { font-weight: 600; color: var(--ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .row-name small { display: block; font-weight: 400; color: var(--muted); font-size: 12.5px; overflow: hidden; text-overflow: ellipsis; }
            .track { height: 9px; border-radius: 999px; background: var(--tint); overflow: hidden; }
            .fill { height: 100%; background: var(--accent); border-radius: 999px; }
            .row-num { text-align: right; font-variant-numeric: tabular-nums; color: var(--muted); font-size: 14px; white-space: nowrap; }
            .row-num b { color: var(--ink); }

            .table-wrap { margin-top: 16px; overflow-x: auto; border: 1px solid var(--rule); border-radius: 12px; background: var(--card); }
            table { width: 100%; border-collapse: collapse; font-size: 14.5px; }
            th, td { padding: 10px 14px; text-align: left; vertical-align: top; border-bottom: 1px solid var(--rule); }
            th { font-size: 12px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); font-weight: 700; white-space: nowrap; background: var(--tint); }
            tr:last-child td { border-bottom: 0; }
            td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
            td small { display: block; color: var(--muted); font-size: 12.5px; }
            .cs { font-weight: 700; color: var(--ink); }
            .badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 11.5px; font-weight: 700; white-space: nowrap; background: var(--tint); color: var(--accent); }
            .badge.done { background: #e3f4ea; color: var(--good); }
            .pager { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 14px; font-size: 14.5px; color: var(--muted); }
            .pager a { color: var(--accent); font-weight: 600; text-decoration: none; }
            .pager a:hover { text-decoration: underline; }

            .empty-state { margin-top: 36px; background: var(--card); border: 1px solid var(--rule); border-radius: 16px; padding: 28px; max-width: 760px; }
            .empty-state h2 { margin-top: 0; }
            .empty-state ol { margin: 12px 0 0; padding-left: 20px; }
            .empty-state li { margin-top: 6px; }

            .dev { margin-top: 28px; display: flex; flex-wrap: wrap; align-items: center; gap: 10px 12px; background: var(--card); border: 1px dashed var(--rule); border-radius: 12px; padding: 12px 16px; }
            .dev-label { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; font-weight: 700; color: var(--muted); margin-right: 4px; }
            .btn { display: inline-flex; align-items: center; padding: 7px 14px; border-radius: 999px; background: var(--accent); color: #fff; text-decoration: none; font-size: 14px; font-weight: 600; }
            .btn:hover { background: var(--ink); }
            button.btn { border: 0; font-family: inherit; cursor: pointer; }
            button.btn:disabled { opacity: .6; cursor: progress; }
            .btn.danger { background: #B3261E; }
            .btn.danger:hover { background: #7f1b15; }
            .admin form { margin: 0; }
            .dev + .dev { margin-top: 12px; }

            footer { margin-top: 56px; border-top: 1px solid var(--rule); padding: 28px 0 34px; font-size: 13.5px; color: var(--muted); text-align: center; }
            footer a { color: var(--accent); text-decoration: none; }
            footer a:hover { text-decoration: underline; }
            @media (max-width: 640px) {
                .bar-top { gap: 12px; }
                .links a { padding: 6px 8px; }
                .live-item .pax { margin-left: 0; }
            }
        </style>
    </head>
    <body>
        @include('partials.flash')

        @php
            $n = fn ($v) => number_format((float) $v);
            $hm = fn (?int $m) => $m === null ? '—' : intdiv($m, 60).'h '.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT).'m';
            $pct = fn (?float $v) => $v === null ? '—' : round($v * 100).'%';
            $s = $summary;
            $period = $year === null ? 'all time' : 'in '.$year;
            $airport = fn (string $icao) => $airportNames[$icao] ?? null;
        @endphp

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
                    <h1>G'day, {{ $user->fullName('F') ?? 'Captain' }}</h1>
                    <p>Every flight OzPAX has tracked for CID {{ $user->id }}, and the passengers who flew with you.</p>

                    @if ($years !== [])
                        <nav class="chips" aria-label="Period">
                            <a class="chip" href="{{ route('my-stats') }}" @if ($year === null) aria-current="page" @endif>All time</a>
                            @foreach ($years as $y)
                                <a class="chip" href="{{ route('my-stats', ['year' => $y]) }}" @if ($year === $y) aria-current="page" @endif>{{ $y }}</a>
                            @endforeach
                        </nav>
                    @endif
                </div>
            </div>
        </header>

        <main class="wrap">
            @can('developer')
                <nav class="dev" aria-label="Developer tools">
                    <span class="dev-label">Developer</span>
                    <a class="btn" href="{{ route('past-flights.changes') }}">Reroute changes</a>
                    <a class="btn" href="{{ route('aircraft-types') }}">Aircraft types</a>
                </nav>
            @endcan

            @can('lead-developer')
                <nav class="dev admin" aria-label="Admin tools">
                    <span class="dev-label">Admin</span>
                    <form method="POST" action="{{ route('admin.itineraries.generate') }}" data-confirm="Generate a new batch of passenger itineraries now?">
                        @csrf
                        <button class="btn" type="submit">Generate itineraries</button>
                    </form>
                    <form method="POST" action="{{ route('admin.airports.reclassify') }}" data-confirm="Re-check which airports are in VATPAC airspace?">
                        @csrf
                        <button class="btn" type="submit">Reclassify VATPAC airports</button>
                    </form>
                    <form method="POST" action="{{ route('admin.itineraries.clear') }}" data-confirm="Clear every itinerary under way? All waiting and boarded passengers will be removed. This cannot be undone.">
                        @csrf
                        <button class="btn danger" type="submit">Clear all itineraries</button>
                    </form>
                </nav>
                <script>
                    document.querySelectorAll('.admin form').forEach(form => form.addEventListener('submit', event => {
                        if (! confirm(form.dataset.confirm)) {
                            event.preventDefault();
                            return;
                        }
                        form.closest('.admin').querySelectorAll('button').forEach(button => button.disabled = true);
                        form.querySelector('button').textContent = 'Working…';
                    }));
                </script>
            @endcan

            @if ($live->isNotEmpty())
                <section class="live" aria-label="Flying now">
                    @foreach ($live as $session)
                        <div class="live-item">
                            <span class="pulse" aria-hidden="true"></span>
                            <span class="live-cs">{{ $session->callsign }}</span>
                            <span>{{ $session->dep ?? '????' }} &rarr; {{ $session->arr ?? '????' }}</span>
                            <span class="meta">
                                {{ $session->aircraft_icao }}
                                &middot; {{ $session->status === 'airborne' ? 'In the air'.($session->altitude ? ' at '.$n($session->altitude).' ft' : '') : ($session->boarding_locked_at ? 'Doors closed' : 'Boarding') }}
                            </span>
                            <span class="pax">{{ $n($session->boarded_passengers_count) }} PAX on board</span>
                        </div>
                    @endforeach
                </section>
            @endif

            @if ($s['flights'] === 0)
                <section class="empty-state">
                    <h2>No flights tracked {{ $period }} yet</h2>
                    <p class="sub">OzPAX records a flight once it lands. To have yours counted:</p>
                    <ol>
                        <li>Connect to VATSIM with CID {{ $user->id }} and file a flight plan departing from or arriving at an airport in VATPAC airspace.</li>
                        <li>Sit at the departure airport before your filed departure time, so waiting passengers can board.</li>
                        <li>Fly it and land at a different airport. The flight, and everyone on board, shows up here.</li>
                    </ol>
                </section>
            @else
                <h2>Overview</h2>
                <p class="sub">{{ ucfirst($period) }}, from {{ $s['first']->format('j M Y') }} to {{ $s['latest']->format('j M Y') }}.</p>
                <div class="cards">
                    <div class="card hero">
                        <div class="card-label">Passengers moved</div>
                        <div class="card-value">{{ $n($s['pax']) }}</div>
                        <div class="card-note">{{ $n($s['unique_pax']) }} different people</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Flights tracked</div>
                        <div class="card-value">{{ $n($s['flights']) }}</div>
                        <div class="card-note">{{ $n($s['flights_with_pax']) }} with passengers</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Delivered to destination</div>
                        <div class="card-value">{{ $n($s['delivered']) }}</div>
                        <div class="card-note">final leg of their trip</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Dropped off to connect</div>
                        <div class="card-value">{{ $n($s['connecting']) }}</div>
                        <div class="card-note">continued on another flight</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Time flown</div>
                        <div class="card-value">{{ $n(intdiv($s['minutes'], 60)) }}<small>h</small> {{ $s['minutes'] % 60 }}<small>m</small></div>
                        <div class="card-note">takeoff to touchdown</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Distance flown</div>
                        <div class="card-value">{{ $n($s['distance_nm']) }}<small>nm</small></div>
                        <div class="card-note">great-circle, airport to airport</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Passenger-miles</div>
                        <div class="card-value">{{ $n($s['pax_nm']) }}<small>nm</small></div>
                        <div class="card-note">each passenger &times; distance</div>
                    </div>
                    @if ($rank)
                        <div class="card">
                            <div class="card-label">Pilot ranking</div>
                            <div class="card-value">#{{ $n($rank['position']) }}<small>of {{ $n($rank['pilots']) }}</small></div>
                            <div class="card-note">{{ $rank['share'] >= 0.001 ? number_format($rank['share'] * 100, 1).'%' : '<0.1%' }} of all PAX moved</div>
                        </div>
                    @endif
                </div>

                <div class="cards">
                    <div class="card">
                        <div class="card-label">Average load</div>
                        <div class="card-value">{{ $s['avg_pax'] === null ? '—' : number_format($s['avg_pax'], 1) }}<small>PAX</small></div>
                        <div class="card-note">{{ $pct($s['avg_load']) }} of seats filled</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Full flights</div>
                        <div class="card-value">{{ $n($s['full_flights']) }}</div>
                        <div class="card-note">every seat taken</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Airports</div>
                        <div class="card-value">{{ $n($s['airports']) }}</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Routes</div>
                        <div class="card-value">{{ $n($s['routes']) }}</div>
                    </div>
                    <div class="card">
                        <div class="card-label">Aircraft types</div>
                        <div class="card-value">{{ $n($s['aircraft_types']) }}</div>
                    </div>
                </div>

                <h2>Passengers by month</h2>
                <p class="sub">{{ $year === null ? 'The last twelve months.' : 'Each month of '.$year.'.' }}</p>
                @php($peak = max(1, max(array_column($monthly, 'pax'))))
                <div class="chart">
                    <div class="cols">
                        @foreach ($monthly as $m)
                            <div class="col {{ $m['pax'] === 0 ? 'empty' : '' }}" style="--h: {{ round($m['pax'] / $peak * 100, 1) }}%" tabindex="0">
                                <span class="col-bar"></span>
                                @if ($m['pax'] > 0)<span class="col-label">{{ $n($m['pax']) }}</span>@endif
                                <span class="tip">{{ $m['long'] }}: {{ $n($m['pax']) }} PAX on {{ $n($m['flights']) }} {{ Str::plural('flight', $m['flights']) }}</span>
                            </div>
                        @endforeach
                    </div>
                    <div class="months">
                        @foreach ($monthly as $m)
                            <span class="{{ $m['current'] ? 'now' : '' }}">{{ $m['label'] }}</span>
                        @endforeach
                    </div>
                </div>

                <h2>Personal bests</h2>
                <div class="cards">
                    @foreach ([
                        ['most_pax', 'Most passengers', fn ($f) => $n($f->pax).'<small>PAX</small>'],
                        ['most_delivered', 'Most delivered home', fn ($f) => $n($f->delivered).'<small>PAX</small>'],
                        ['longest', 'Longest flight', fn ($f) => $n($f->distance_nm).'<small>nm</small>'],
                        ['longest_time', 'Longest time aloft', fn ($f) => e($hm($f->minutes))],
                    ] as [$key, $label, $value])
                        @if ($f = $records[$key])
                            <div class="card">
                                <div class="card-label">{{ $label }}</div>
                                <div class="card-value small">{!! $value($f) !!}</div>
                                <div class="card-note">{{ $f->callsign }} &middot; {{ $f->dep }}&ndash;{{ $f->arr }} &middot; {{ $f->landed_at->format('j M Y') }}</div>
                            </div>
                        @endif
                    @endforeach
                </div>

                <div class="grid3">
                    <section>
                        <h2>Top routes</h2>
                        @php($most = max(1, $routes->max('flights')))
                        <div class="rows">
                            @foreach ($routes as $r)
                                <div class="row">
                                    <div class="row-name">{{ $r['dep'] }} &rarr; {{ $r['arr'] }}<small>{{ $r['distance_nm'] ? $n($r['distance_nm']).' nm · ' : '' }}{{ $n($r['pax']) }} PAX</small></div>
                                    <div class="track"><div class="fill" style="width: {{ round($r['flights'] / $most * 100) }}%"></div></div>
                                    <div class="row-num"><b>{{ $n($r['flights']) }}</b> {{ Str::plural('flight', $r['flights']) }}</div>
                                </div>
                            @endforeach
                        </div>
                    </section>

                    <section>
                        <h2>Top airports</h2>
                        @php($most = max(1, $airports->max(fn ($a) => $a['departures'] + $a['arrivals'])))
                        <div class="rows">
                            @foreach ($airports as $a)
                                <div class="row">
                                    <div class="row-name" title="{{ $a['name'] }}">{{ $a['icao'] }}<small>{{ $a['name'] ?? 'Unknown airport' }}</small></div>
                                    <div class="track"><div class="fill" style="width: {{ round(($a['departures'] + $a['arrivals']) / $most * 100) }}%"></div></div>
                                    <div class="row-num" title="{{ $a['departures'] }} departures, {{ $a['arrivals'] }} arrivals"><b>{{ $n($a['departures'] + $a['arrivals']) }}</b> mvts</div>
                                </div>
                            @endforeach
                        </div>
                    </section>

                    <section>
                        <h2>Aircraft flown</h2>
                        @php($most = max(1, $aircraft->max('flights')))
                        <div class="rows">
                            @foreach ($aircraft as $a)
                                <div class="row">
                                    <div class="row-name" title="{{ $a['name'] }}">{{ $a['type'] }}<small>{{ $a['name'] ?? 'Unknown type' }} · {{ $hm($a['minutes']) }}</small></div>
                                    <div class="track"><div class="fill" style="width: {{ round($a['flights'] / $most * 100) }}%"></div></div>
                                    <div class="row-num"><b>{{ $n($a['flights']) }}</b> {{ Str::plural('flight', $a['flights']) }}</div>
                                </div>
                            @endforeach
                        </div>
                    </section>
                </div>

                @if ($frequentFlyers->isNotEmpty())
                    <h2>Frequent flyers</h2>
                    <p class="sub">Passengers who have chosen your flights more than once.</p>
                    <div class="cards">
                        @foreach ($frequentFlyers as $p)
                            <div class="card">
                                <div class="card-label">{{ $p->name ?? 'Passenger #'.$p->id }}</div>
                                <div class="card-value small">{{ $n($p->legs) }} flights</div>
                                <div class="card-note">
                                    Heading to {{ $p->destination }}
                                    @if ($p->status === 'completed') &middot; <span class="badge done">Arrived</span> @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif

                <h2>Flight log</h2>
                <p class="sub">{{ $n($flights->total()) }} {{ Str::plural('flight', $flights->total()) }} {{ $period }}, newest first.</p>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Callsign</th>
                                <th>Route</th>
                                <th>Aircraft</th>
                                <th class="num">PAX</th>
                                <th class="num">Load</th>
                                <th class="num">Distance</th>
                                <th class="num">Time</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($flights as $f)
                                <tr>
                                    <td>{{ $f->landed_at->format('j M Y') }}<small>landed {{ $f->landed_at->format('H:i') }}Z</small></td>
                                    <td class="cs">{{ $f->callsign }}</td>
                                    <td>{{ $f->dep }} &rarr; {{ $f->arr }}<small>{{ $airport($f->dep) ?? '' }}{{ $airport($f->dep) && $airport($f->arr) ? ' – ' : '' }}{{ $airport($f->arr) ?? '' }}</small></td>
                                    <td>{{ $f->aircraft_icao ?? '—' }}</td>
                                    <td class="num">{{ $n($f->pax) }}@if ($f->pax > 0)<small>{{ $n($f->delivered) }} delivered</small>@endif</td>
                                    <td class="num">{{ $f->pax > 0 ? $pct($f->load) : '—' }}<small>{{ $n($f->capacity) }} seats</small></td>
                                    <td class="num">{{ $f->distance_nm !== null ? $n($f->distance_nm).' nm' : '—' }}</td>
                                    <td class="num">{{ $hm($f->minutes) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($flights->hasPages())
                    <nav class="pager" aria-label="Flight log pages">
                        <span>@if ($flights->previousPageUrl())<a href="{{ $flights->previousPageUrl() }}">&larr; Newer</a>@endif</span>
                        <span>Page {{ $flights->currentPage() }} of {{ $flights->lastPage() }}</span>
                        <span>@if ($flights->nextPageUrl())<a href="{{ $flights->nextPageUrl() }}">Older &rarr;</a>@endif</span>
                    </nav>
                @endif
            @endif
        </main>

        <footer>
            &copy; Joshua Micallef, {{ date('Y') }} &middot; OzPAX, an <a href="https://ozsystems.org">OzSystems</a> project &middot; <a href="{{ route('credits') }}">Credits</a>
        </footer>
    </body>
</html>
