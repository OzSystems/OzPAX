@extends('layouts.dashboard')

@section('title', 'Dashboard')
@section('heading')G'day, {{ $user->fullName('F') ?? 'Captain' }}@endsection
@section('lede')Your OzPax dashboard: your flight now, your passengers, and where they'd like to go next.@endsection

@push('head')
    <style>
        .split { display: grid; grid-template-columns: minmax(0, 2fr) minmax(280px, 1fr); gap: 0 32px; align-items: start; }
        .panel { margin-top: 16px; background: var(--card); border: 1px solid var(--rule); border-radius: 12px; padding: 16px 18px; }
        .panel + .panel { margin-top: 12px; }
        .panel h3 { margin: 0; font-size: 16px; color: var(--ink); }
        .panel p { margin: 4px 0 0; font-size: 14.5px; color: var(--muted); }
        .panel dl { margin: 10px 0 0; display: grid; grid-template-columns: auto 1fr; gap: 4px 14px; font-size: 14.5px; }
        .panel dt { color: var(--muted); }
        .panel dd { margin: 0; color: var(--ink); font-weight: 600; }
        .action { display: block; text-decoration: none; }
        .action:hover { border-color: var(--sky); }
        .action h3::after { content: ' \2192'; color: var(--accent); }
        .quick { display: grid; grid-template-columns: 1fr 1fr auto; gap: 8px; margin-top: 12px; }
        .quick input { min-width: 0; font: 500 15px var(--sans); color: var(--ink); padding: 8px 10px; border: 1px solid var(--rule); border-radius: 8px; background: var(--bg); text-transform: uppercase; }
        .quick input::placeholder { text-transform: none; color: #A0A8B8; }
        .quick button { font: 700 14px var(--sans); padding: 8px 14px; border: 0; border-radius: 8px; background: var(--accent); color: #fff; cursor: pointer; }
        .more { margin-top: 10px; font-size: 14.5px; }
        .more a { color: var(--accent); font-weight: 600; text-decoration: none; }
        .quiet { margin-top: 16px; color: var(--muted); }
        @media (max-width: 860px) { .split { grid-template-columns: 1fr; } }
    </style>
@endpush

@php
    $n = fn ($v) => number_format((float) $v);
    $s = $summary;
    $airport = fn (string $icao) => $airportNames[$icao] ?? null;
@endphp

@section('content')
    <div class="split">
        <div>
            <h2>My current flight</h2>
            @if ($live->isNotEmpty())
                <section class="live" aria-label="Flying now" style="margin-top: 16px">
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
            @else
                <p class="quiet">You're not flying on VATSIM right now. {{ $n($waiting) }} passengers are waiting for a flight: <a href="{{ route('plan-flight') }}">plan one</a>.</p>
            @endif

            <h2>My figures</h2>
            <div class="cards">
                <div class="card hero">
                    <div class="card-label">Passengers flown</div>
                    <div class="card-value">{{ $n($s['pax']) }}</div>
                    <div class="card-note">{{ $n($s['unique_pax']) }} different people</div>
                </div>
                <div class="card">
                    <div class="card-label">Flights</div>
                    <div class="card-value">{{ $n($s['flights']) }}</div>
                    <div class="card-note">{{ $n($s['flights_with_pax']) }} with passengers</div>
                </div>
                <div class="card">
                    <div class="card-label">Got them home</div>
                    <div class="card-value">{{ $n($s['delivered']) }}</div>
                    <div class="card-note">flown to their destination</div>
                </div>
                <div class="card">
                    <div class="card-label">Pilot ranking</div>
                    @if ($rank)
                        <div class="card-value">#{{ $n($rank['position']) }}<small>of {{ $n($rank['pilots']) }}</small></div>
                        <div class="card-note">by passengers flown</div>
                    @else
                        <div class="card-value small">Unranked</div>
                        <div class="card-note">fly passengers to get a place</div>
                    @endif
                </div>
            </div>

            <h2>Recent flights</h2>
            @if ($recent->isEmpty())
                <p class="quiet">No flights yet. Fly from an airport in VATPAC with a flight plan filed, and they'll show up here.</p>
            @else
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Date</th><th>Callsign</th><th>Route</th><th>Aircraft</th><th class="num">PAX</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($recent as $f)
                                <tr>
                                    <td>{{ $f->landed_at->format('j M Y') }}<small>landed {{ $f->landed_at->format('H:i') }}Z</small></td>
                                    <td class="cs">{{ $f->callsign }}</td>
                                    <td>{{ $f->dep }} &rarr; {{ $f->arr }}<small>{{ $airport($f->dep) ?? '' }}{{ $airport($f->dep) && $airport($f->arr) ? ' – ' : '' }}{{ $airport($f->arr) ?? '' }}</small></td>
                                    <td>{{ $f->aircraft_icao ?? '—' }}</td>
                                    <td class="num">{{ $n($f->pax) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="more"><a href="{{ route('my-stats') }}">All my flights and stats &rarr;</a></p>
            @endif
        </div>

        <aside>
            <h2>My profile</h2>
            <div class="panel">
                <h3>{{ $user->fullName('FL') ?? 'CID '.$user->id }}</h3>
                <dl>
                    <dt>CID</dt><dd>{{ $user->id }}</dd>
                    @if ($user->roleNames() !== [])
                        <dt>Role</dt><dd>{{ $user->roleNames()[0] }}</dd>
                    @endif
                </dl>
            </div>

            <h2>Plan a flight</h2>
            <div class="panel">
                <p>Find the flight that carries the most waiting passengers.</p>
                <form class="quick" method="get" action="{{ route('plan-flight') }}">
                    <input name="dep" placeholder="From, e.g. YSSY" maxlength="4" aria-label="Departure" autocomplete="off">
                    <input name="aircraft" placeholder="Type, e.g. B738" maxlength="4" aria-label="Aircraft type" autocomplete="off">
                    <button type="submit">Go</button>
                </form>
            </div>
            <a class="panel action" href="{{ route('my-stats') }}">
                <h3>My stats</h3>
                <p>Every flight, route and passenger, by year.</p>
            </a>
        </aside>
    </div>
@endsection
