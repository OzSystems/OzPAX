@extends('layouts.dashboard')

@section('title', 'Dashboard')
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
        .now-plan form { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) auto; gap: 14px; align-items: end; margin-top: 20px; }
        .now-plan label { display: grid; gap: 5px; font-size: 13.5px; font-weight: 600; color: var(--muted); }
        .now-plan input { width: 100%; min-width: 0; padding: 11px 13px; border: 1px solid var(--rule); border-radius: 10px; background: var(--bg); color: var(--ink); font: 600 16px var(--sans); text-transform: uppercase; }
        .now-plan input::placeholder { text-transform: none; font-weight: 400; color: var(--muted); }
        .now-plan button { padding: 13px 24px; border: 0; border-radius: 10px; background: var(--accent); color: #fff; font: 700 15px var(--sans); cursor: pointer; }
        .now-plan button:hover { background: #B8390A; }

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

        @media (max-width: 760px) {
            .now { margin-top: 22px; padding: 20px; }
            .now-route { gap: 14px; }
            .now-plan form { grid-template-columns: 1fr 1fr; }
            .now-plan label:nth-of-type(3), .now-plan button { grid-column: 1 / -1; }
            .figures { grid-template-columns: 1fr 1fr; gap: 22px 0; }
            .figure:nth-child(odd) { padding-left: 0; border-left: 0; }
            .flights li { grid-template-columns: minmax(0, 1fr) auto; padding: 14px 16px; }
            .flights .pax { grid-column: 2; grid-row: 1; }
            .flights .when { text-align: right; }
        }
    </style>
@endpush

@php
    $n = fn ($v) => number_format((float) $v);
    $airport = fn (?string $icao) => $airportNames[$icao] ?? null;
    $last = $recent->first();
@endphp

@section('content')
    @forelse ($live as $session)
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
    @empty
        <section class="now now-plan">
            <h2>Where to next?</h2>
            <p class="sub">{{ $n($waiting) }} {{ Str::plural('passenger', $waiting) }} waiting. Find the flight that carries the most of them{{ $last ? ', starting from where you last landed' : '' }}.</p>
            <form method="get" action="{{ route('plan-flight') }}">
                <label>From
                    <input name="dep" value="{{ $last?->arr }}" placeholder="Any airport" maxlength="4" autocomplete="off">
                </label>
                <label>To
                    <input name="arr" placeholder="Any airport" maxlength="4" autocomplete="off">
                </label>
                <label>Aircraft
                    <input name="aircraft" value="{{ $last?->aircraft_icao }}" placeholder="e.g. B738" maxlength="4" autocomplete="off">
                </label>
                <button type="submit">Find flights</button>
            </form>
        </section>
    @endforelse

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
@endsection
