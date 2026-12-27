@extends('layouts.dashboard')

@section('title', $tab === 'my-stats' ? 'My stats' : 'Dashboard')
@section('heading')G'day, {{ $user->fullName('F') ?? 'Captain' }}@endsection
@section('lede')CID {{ $user->id }}@if ($user->roleNames() !== []) &middot; {{ $user->roleNames()[0] }}@endif @endsection

@push('head')
    <style>
        /* What to do now: the flight under way, or planning the next one */
        .now { margin-top: 32px; border-radius: 18px; padding: 26px 30px; }
        .now + .now { margin-top: 14px; }
        .now-flight { background: linear-gradient(135deg, #0D1424, #1B2540); color: #fff; }
        .now-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 20px; font-size: 14.5px; color: #C7CEDD; }
        .now-top strong { color: #fff; font-size: 16px; }
        .now-state { display: inline-flex; align-items: center; gap: 10px; font-weight: 600; color: #fff; }
        .now-state::before { content: ''; width: 9px; height: 9px; border-radius: 50%; background: #4CC38A; box-shadow: 0 0 0 4px rgba(76, 195, 138, .22); }
        .now-route { display: grid; grid-template-columns: auto minmax(40px, 1fr) auto; align-items: center; gap: 24px; margin: 24px 0; }
        .now-icao { font-size: clamp(32px, 6vw, 52px); line-height: 1; font-weight: 700; letter-spacing: -.03em; }
        .now-name { margin-top: 6px; font-size: 14.5px; color: #C7CEDD; }
        .now-end { text-align: right; }
        .now-line { height: 2px; border-radius: 2px; background: linear-gradient(90deg, rgba(255, 138, 91, .25), var(--sky)); }
        .now-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px 20px; padding-top: 18px; border-top: 1px solid rgba(238, 242, 251, .14); }
        .now-pax { font-size: 15px; color: #C7CEDD; }
        .now-pax b { font-size: 22px; color: #fff; font-variant-numeric: tabular-nums; }
        .now-map { padding: 8px 16px; border-radius: 999px; background: rgba(238, 242, 251, .12); color: #fff; font-size: 14.5px; font-weight: 600; text-decoration: none; }
        .now-map:hover { background: rgba(238, 242, 251, .2); }

        .now-plan { background: var(--card); border: 1px solid var(--rule); }
        .now-plan h2 { margin: 0; font-size: 26px; }
        .now-plan form { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)) auto; gap: 14px; align-items: end; margin-top: 20px; }
        .now-plan label { display: grid; gap: 5px; font-size: 13.5px; font-weight: 600; color: var(--muted); }
        .now-plan input { width: 100%; min-width: 0; padding: 11px 13px; border: 1px solid var(--rule); border-radius: 10px; background: var(--bg); color: var(--ink); font: 600 16px var(--sans); text-transform: uppercase; }
        .now-plan input::placeholder { text-transform: none; font-weight: 400; color: var(--muted); }
        .now-plan button { padding: 13px 24px; border: 0; border-radius: 10px; background: var(--accent); color: #fff; font: 700 15px var(--sans); cursor: pointer; }
        .now-plan button:hover { background: #B8390A; }

        .now-plan summary { display: flex; align-items: center; justify-content: space-between; cursor: pointer; list-style: none; }
        .now-plan summary::-webkit-details-marker { display: none; }
        .now-plan summary::after { content: ''; width: 9px; height: 9px; border: solid var(--muted); border-width: 0 2px 2px 0; transform: translateY(-3px) rotate(45deg); }
        .now-plan[open] summary::after { transform: translateY(3px) rotate(225deg); }
        details.now-plan { padding-block: 18px; }
        details.now-plan h2 { font-size: 19px; }
        .plan-error { margin: 16px 0 0; color: var(--accent); font-size: 14.5px; }
        .plan-results { margin-top: 26px; padding-top: 22px; border-top: 1px solid var(--rule); }
        .plan-results h3 { margin: 0; font-size: 19px; letter-spacing: -.02em; color: var(--ink); outline: none; }
        .plan-results .best { background: #FFF6F1; border-radius: 13px 13px 0 0; }
        .plan-results .best:last-child { border-radius: 13px; }
        .plan-results .pax strong { color: var(--accent); }
        .hint { margin: 14px 0 0; font-size: 14px; color: var(--muted); }
        [data-fragment] { transition: opacity .15s; }
        [data-fragment][aria-busy] { opacity: .5; }

        .figures { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); margin: 28px 0 0; }
        .figure { padding: 2px 24px; border-left: 1px solid var(--rule); }
        .figure:first-child { padding-left: 0; border-left: 0; }
        .figure dt { font-size: 14px; font-weight: 600; color: var(--muted); }
        .figure dd { margin: 4px 0 0; font-size: 32px; line-height: 1.1; font-weight: 700; letter-spacing: -.02em; color: var(--ink); font-variant-numeric: tabular-nums; }
        .figure dd small { margin-left: 4px; font-size: 14.5px; font-weight: 500; letter-spacing: 0; color: var(--muted); }

        .section-head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px 16px; margin-top: 44px; }
        .section-head h2 { margin: 0; }
        .section-head a { color: var(--accent); font-size: 14.5px; font-weight: 600; text-decoration: none; }
        .section-head a:hover { text-decoration: underline; }
        .flights { list-style: none; margin: 14px 0 0; padding: 0; background: var(--card); border: 1px solid var(--rule); border-radius: 14px; }
        .flights li { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr) minmax(0, 1fr) 90px; gap: 4px 20px; align-items: center; padding: 14px 20px; border-top: 1px solid var(--rule); }
        .flights li:first-child { border-top: 0; }
        .flights strong { color: var(--ink); }
        .flights small { display: block; font-size: 13px; color: var(--muted); }
        .flights .pax { text-align: right; font-variant-numeric: tabular-nums; }
        .none { margin: 14px 0 0; color: var(--muted); }

        /* My stats */
        .years { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 28px; }
        .years a { padding: 5px 14px; border-radius: 999px; border: 1px solid var(--rule); background: var(--card); color: var(--text); font-size: 14px; font-weight: 600; text-decoration: none; }
        .years a:hover { border-color: var(--muted); }
        .years a[aria-current] { background: var(--ink); border-color: var(--ink); color: #fff; }
        .years + .now { margin-top: 16px; }
        .now-route.totals { grid-template-columns: 1fr auto; }
        .figure .note { margin-top: 3px; font-size: 13px; line-height: 1.4; font-weight: 400; letter-spacing: 0; color: var(--muted); }
        .section-head .sub { margin: 0; }
        .panel { margin-top: 14px; background: var(--card); border: 1px solid var(--rule); border-radius: 14px; }
        .chart { padding: 34px 20px 14px; }
        .cols { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 2px; height: 180px; align-items: end; border-bottom: 1px solid var(--rule); }
        .col { position: relative; height: 100%; display: flex; align-items: flex-end; justify-content: center; outline-offset: -2px; }
        .col-bar { width: min(32px, 72%); height: var(--h); min-height: 2px; background: var(--accent); border-radius: 4px 4px 0 0; }
        .col.empty .col-bar { background: var(--rule); }
        .col:hover .col-bar, .col:focus-visible .col-bar { background: var(--sky); }
        .col-label { position: absolute; bottom: calc(var(--h) + 4px); font: 600 12px var(--sans); color: var(--text); font-variant-numeric: tabular-nums; white-space: nowrap; }
        .tip { position: absolute; bottom: calc(var(--h) + 24px); left: 50%; transform: translateX(-50%); z-index: 2; background: var(--ink); color: #fff; padding: 5px 9px; border-radius: 6px; font-size: 12.5px; white-space: nowrap; opacity: 0; pointer-events: none; transition: opacity .12s; }
        .col:nth-child(-n+3) .tip { left: 0; transform: none; }
        .col:nth-last-child(-n+3) .tip { left: auto; right: 0; transform: none; }
        .col:hover .tip, .col:focus-visible .tip { opacity: 1; }
        .months { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 2px; margin-top: 6px; font-size: 12px; color: var(--muted); text-align: center; }
        .months .this-month { color: var(--ink); font-weight: 700; }
        .tops { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0 20px; }
        .rows { display: grid; gap: 14px; padding: 18px 20px; }
        .row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 6px 12px; align-items: end; font-size: 15px; }
        .row-name { font-weight: 600; color: var(--ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .row-name small { display: block; font-weight: 400; color: var(--muted); font-size: 13px; overflow: hidden; text-overflow: ellipsis; }
        .row-num { font-variant-numeric: tabular-nums; color: var(--muted); font-size: 14px; white-space: nowrap; }
        .row-num b { color: var(--ink); }
        .track { grid-column: 1 / -1; height: 5px; border-radius: 999px; background: var(--tint); overflow: hidden; }
        .fill { height: 100%; background: var(--accent); border-radius: 999px; }
        .flights.flyers li { grid-template-columns: minmax(0, 1fr) auto; }
        .flights.log li { grid-template-columns: minmax(0, 1.6fr) minmax(0, .8fr) minmax(0, 1fr) minmax(0, .8fr) minmax(0, 1.2fr) 90px; }
        .pager { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 14px; font-size: 14.5px; color: var(--muted); }
        .pager a { color: var(--accent); font-weight: 600; text-decoration: none; }
        .pager a:hover { text-decoration: underline; }

        @media (max-width: 760px) {
            .tops { grid-template-columns: minmax(0, 1fr); }
            .chart { padding-inline: 10px; }
            .col-label, .months { font-size: 10.5px; }
            .now { margin-top: 22px; padding: 20px; }
            .now-route { gap: 14px; }
            .now-plan form { grid-template-columns: 1fr 1fr; }
            .now-plan button { grid-column: 1 / -1; }
            .figures { grid-template-columns: 1fr 1fr; gap: 22px 0; }
            .figure:nth-child(odd) { padding-left: 0; border-left: 0; }
            .flights li, .flights.log li { grid-template-columns: minmax(0, 1fr) auto; padding: 14px 16px; }
            .flights .pax { grid-column: 2; grid-row: 1; }
            .flights .when, .flights .load { text-align: right; }
        }
    </style>
@endpush

@php
    $n = fn ($v) => number_format((float) $v);
    $airport = fn (?string $icao) => $airportNames[$icao] ?? null;
@endphp

@section('content')
    <div data-panel data-title="Dashboard" data-url="{{ route('dashboard') }}" @if ($tab !== 'dashboard') hidden @endif>
    @foreach ($live as $session)
        <section class="now now-flight" aria-label="Flying now">
            <div class="now-top">
                <span class="now-state">{{ $session->status === 'airborne' ? 'In the air'.($session->altitude ? ' at '.$n($session->altitude).' ft' : '') : ($session->boarding_locked_at ? 'Doors closed' : 'Boarding') }}</span>
                <span><strong>{{ $session->callsign }}</strong>@if ($session->aircraft_icao) &middot; {{ $session->aircraft_icao }}@endif</span>
            </div>
            <div class="now-route">
                <div>
                    <div class="now-icao">{{ $session->dep ?? '????' }}</div>
                    <div class="now-name">{{ $airport($session->dep) }}</div>
                </div>
                <div class="now-line" role="img" aria-label="to"></div>
                <div class="now-end">
                    <div class="now-icao">{{ $session->arr ?? '????' }}</div>
                    <div class="now-name">{{ $airport($session->arr) }}</div>
                </div>
            </div>
            <div class="now-foot">
                <span class="now-pax"><b>{{ $n($session->boarded_passengers_count) }}</b> {{ Str::plural('passenger', $session->boarded_passengers_count) }} on board</span>
                <a class="now-map" href="{{ route('live') }}">Open the live map</a>
            </div>
        </section>
    @endforeach

    {{-- Flying, planning the next one waits closed under the flight --}}
    @if ($live->isEmpty())
        <section class="now now-plan">
            <h2>Where to next?</h2>
            <div data-fragment="planner">@include('dashboard.planner', $planner)</div>
        </section>
    @else
        <details class="now now-plan" @if ($planner['asked']) open @endif>
            <summary><h2>Plan your next flight</h2></summary>
            <div data-fragment="planner">@include('dashboard.planner', $planner)</div>
        </details>
    @endif

    <dl class="figures" aria-label="My figures">
        <div class="figure"><dt>Passengers flown</dt><dd>{{ $n($summary['pax']) }}</dd></div>
        <div class="figure"><dt>Flights</dt><dd>{{ $n($summary['flights']) }}</dd></div>
        <div class="figure"><dt>Flown to their destination</dt><dd>{{ $n($summary['delivered']) }}</dd></div>
        <div class="figure"><dt>Pilot ranking</dt><dd>@if ($rank)#{{ $n($rank['position']) }}<small>of {{ $n($rank['pilots']) }}</small>@else&ndash;@endif</dd></div>
    </dl>

    <div class="section-head">
        <h2>Recent flights</h2>
        @if ($recent->isNotEmpty())<a href="{{ route('my-stats') }}">All flights and stats</a>@endif
    </div>
    @if ($recent->isEmpty())
        <p class="none">No flights yet. File a flight plan to or from an airport in VATPAC airspace, and your flight shows here once you land.</p>
    @else
        <ul class="flights">
            @foreach ($recent as $f)
                <li>
                    <div><strong>{{ $f->dep }} &rarr; {{ $f->arr }}</strong><small>{{ collect([$airport($f->dep), $airport($f->arr)])->filter()->implode(' to ') }}</small></div>
                    <div>{{ $f->callsign }}<small>{{ $f->aircraft_icao }}</small></div>
                    <div class="when">{{ $f->landed_at->format('j M Y') }}<small>landed {{ $f->landed_at->format('H:i') }}Z</small></div>
                    <div class="pax"><strong>{{ $n($f->pax) }}</strong><small>{{ Str::plural('passenger', $f->pax) }}</small></div>
                </li>
            @endforeach
        </ul>
    @endif
    </div>

    <div data-panel data-title="My stats" data-url="{{ route('my-stats') }}" @if ($tab !== 'my-stats') hidden @endif>
        <div data-fragment="stats">@include('dashboard.stats', $stats)</div>
    </div>

    <script type="module" src="{{ asset('js/dashboard.js') }}?v={{ filemtime(public_path('js/dashboard.js')) }}"></script>
@endsection
