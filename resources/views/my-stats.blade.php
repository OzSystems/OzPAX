@extends('layouts.dashboard')

@section('title', 'My stats')
@section('heading', 'My stats')
@section('lede')Every flight OzPax has tracked for CID {{ $user->id }}, and the passengers who flew with you.@endsection

@push('head')
    <style>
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

        .badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 11.5px; font-weight: 700; white-space: nowrap; background: var(--tint); color: var(--accent); }
        .badge.done { background: #e3f4ea; color: var(--good); }
        .pager { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 14px; font-size: 14.5px; color: var(--muted); }
        .pager a { color: var(--accent); font-weight: 600; text-decoration: none; }
        .pager a:hover { text-decoration: underline; }
    </style>
@endpush

@php
    $n = fn ($v) => number_format((float) $v);
    $hm = fn (?int $m) => $m === null ? '—' : intdiv($m, 60).'h '.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT).'m';
    $pct = fn (?float $v) => $v === null ? '—' : round($v * 100).'%';
    $s = $summary;
    $period = $year === null ? 'all time' : 'in '.$year;
    $airport = fn (string $icao) => $airportNames[$icao] ?? null;
@endphp

@section('intro')
    @if ($years !== [])
        <nav class="chips" aria-label="Period">
            <a class="chip" href="{{ route('my-stats') }}" @if ($year === null) aria-current="page" @endif>All time</a>
            @foreach ($years as $y)
                <a class="chip" href="{{ route('my-stats', ['year' => $y]) }}" @if ($year === $y) aria-current="page" @endif>{{ $y }}</a>
            @endforeach
        </nav>
    @endif
@endsection

@section('content')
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
            <p class="sub">OzPax records a flight once it lands. To have yours counted:</p>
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
@endsection
