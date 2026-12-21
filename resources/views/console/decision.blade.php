@extends('console.layout')

@php
    $connectText = [
        'international' => 'International - only boarded by passengers going there',
        'below_hop_tier' => 'Lands below Tier '.config('passengers.hop_min_tier').' - never a connecting stop',
        'weak_leg' => 'Flown under '.config('passengers.min_connection_flights').' times in 8 weeks - too rare to connect onto',
    ];
    $outcomePill = ['this' => ['good', 'Wanted this flight'], 'other' => ['quiet', 'Preferred another'], 'none' => ['quiet', 'Kept waiting']];
@endphp

@section('title', $decision->callsign)
@section('crumbs', 'Boarding lock')
@section('heading', $decision->callsign.' · '.$decision->dep.' → '.$decision->arr)
@section('lede', 'Boarding locked '.$decision->decided_at?->format('j M Y H:i:s').' UTC'.($decision->aircraft_icao ? ' · '.$decision->aircraft_icao : '').($decision->cid ? ' · CID '.$decision->cid : ''))

@section('content')
    @if ($passenger !== null)
        <div class="card" style="margin-bottom:16px;border-color:var(--sky)">
            <div class="stat"><div class="label"><a href="{{ route('console.passenger', $passenger) }}">{{ $passenger->name?->full_name ?? 'Passenger #'.$passenger->id }}</a>, going to {{ $passenger->destination_icao }}</div></div>
            @if ($passengerGroup === null)
                <p class="muted" style="margin:4px 0 0">Not in this lock's record of who was waiting here.</p>
            @else
                @php [$tone, $label] = $outcomePill[$passengerGroup['outcome']] ?? ['quiet', $passengerGroup['outcome']]; @endphp
                <p style="margin:4px 0 0"><span class="pill {{ $tone }}">{{ $label }}</span> {{ $passengerGroup['detail'] }}</p>
            @endif
        </div>
    @endif

    <div class="grid">
        <div class="card stat"><div class="label">Waiting at {{ $decision->dep }}</div><div class="value">{{ number_format($decision->waiting) }}</div></div>
        <div class="card stat"><div class="label">Wanted it to fly direct</div><div class="value">{{ number_format($decision->wanted_terminus) }}</div></div>
        <div class="card stat"><div class="label">Wanted it to connect</div><div class="value">{{ number_format($decision->wanted_connection) }}</div></div>
        <div class="card stat"><div class="label">Boarded / seats</div><div class="value">{{ number_format($decision->boarded) }} / {{ number_format($decision->seats) }}</div></div>
    </div>

    <h2>Flights on the ground at {{ $decision->dep }}</h2>
    <p class="muted">Every flight the waiting passengers weighed this one against. Direct flights are always taken by passengers going there; the last column is whether a flight could be a connection for anyone else.</p>
    @if (empty($decision->candidates))
        <div class="card empty">Nobody was waiting, so nothing was weighed.</div>
    @else
        <div class="table-scroll">
            <table>
                <thead><tr><th>Flight</th><th>To</th><th>Tier</th><th class="num">Flights on this leg (8 wk)</th><th>As a connection</th></tr></thead>
                <tbody>
                    @foreach ($decision->candidates as $c)
                        <tr @class(['this' => $c['this'] ?? false])>
                            <td><strong>{{ $c['callsign'] }}</strong> @if ($c['this'] ?? false)<span class="pill">this flight</span>@endif</td>
                            <td class="mono">{{ $c['arr'] }}</td>
                            <td>{{ $c['tier'] ?? '—' }}</td>
                            <td class="num">{{ number_format($c['flights'] ?? 0) }}</td>
                            <td>
                                @if (($c['connect'] ?? null) === null)
                                    <span class="pill good">Possible</span>
                                @else
                                    <span class="pill warn">No</span> <span class="muted">{{ $connectText[$c['connect']] ?? $c['connect'] }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <h2>Who weighed {{ $decision->callsign }}</h2>
    <p class="muted">Passengers who wanted this flight, or weighed it as a connection and turned it down. Passengers with the same destination and the same number of flights already taken always decide alike, so they are shown together.</p>
    @if ($groups->isEmpty())
        <div class="card empty">{{ $unaffected->isEmpty() ? 'Nobody was waiting.' : 'Nobody waiting here wanted or weighed this flight.' }}</div>
    @else
        <div class="table-scroll">
            <table>
                <thead><tr><th>Going to</th><th class="num">Flown</th><th class="num">Passengers</th><th>Decision</th><th>Why</th><th>Each flight’s chance of getting them there</th></tr></thead>
                <tbody>
                    @foreach ($groups as $g)
                        @php [$tone, $label] = $outcomePill[$g['outcome']] ?? ['quiet', $g['outcome']]; @endphp
                        <tr @class(['this' => $g['outcome'] === 'this'])>
                            <td class="mono">{{ $g['dest'] }}</td>
                            <td class="num">{{ $g['legs'] }}</td>
                            <td class="num">{{ number_format($g['count']) }}</td>
                            <td>
                                <span class="pill {{ $tone }}">{{ $label }}</span>
                                @if ($g['outcome'] === 'other')
                                    <div class="muted">{{ $g['pick_callsign'] }} → {{ $g['pick_arr'] }}</div>
                                @endif
                            </td>
                            <td>{{ $g['detail'] }}</td>
                            <td class="mono">
                                @foreach ($g['scores'] ?? [] as $s)
                                    <div>{{ $callsigns[$s['session_id']] ?? '#'.$s['session_id'] }}: @if (($s['score'] ?? null) === 'farther') lands farther away @elseif (array_key_exists('chance', $s)) {{ $s['chance'] > 0 ? $s['chance'].'%, '.$s['flights'].' more '.($s['flights'] === 1 ? 'flight' : 'flights') : 'no route on' }} @else {{ $s['score'] }} @endif</div>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($unaffected->isNotEmpty())
        @php
            $reasonText = [
                'holds_for_direct' => 'Holding out for a direct flight',
                'out_of_flights' => 'Out of flights - only a direct flight will do',
                'event_direct_only' => 'Event passengers - only a flight straight there will do',
                'no_connection' => 'No flight here can be a connection',
                'no_flights' => 'Nothing else on the ground',
                'chose_other' => 'Chose another flight on the ground',
                'no_onward_route' => 'No stop with a way on to their destination',
                'all_farther' => 'Every connection lands farther away',
            ];
        @endphp
        <h2>Everyone else</h2>
        <div class="card">
            <p style="margin-top:0">{{ number_format($unaffected->sum('count')) }} more passengers, bound for {{ number_format($unaffected->pluck('dest')->unique()->count()) }} destinations, weren't waiting for this flight:</p>
            @foreach ($unaffectedByReason as $reason => $r)
                <details>
                    <summary>{{ $reasonText[$reason] ?? $reason }} · {{ number_format($r['passengers']) }} passengers, {{ $r['groups']->count() }} destinations</summary>
                    <div class="table-scroll" style="margin:8px 0 12px">
                        <table>
                            <thead><tr><th>Going to</th><th class="num">Flown</th><th class="num">Passengers</th><th>Why</th></tr></thead>
                            <tbody>
                                @foreach ($r['groups'] as $g)
                                    <tr>
                                        <td class="mono">{{ $g['dest'] }}</td>
                                        <td class="num">{{ $g['legs'] }}</td>
                                        <td class="num">{{ number_format($g['count']) }}</td>
                                        <td>{{ $g['detail'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endforeach
        </div>
    @endif

    <h2>Boarded ({{ number_format($boarded->count()) }})</h2>
    @if ($boarded->isEmpty())
        <div class="card empty">Nobody boarded.</div>
    @else
        <div class="table-scroll">
            <table>
                <thead><tr><th>Passenger</th><th>Going to</th><th>Status now</th></tr></thead>
                <tbody>
                    @foreach ($boarded->sortBy('destination_icao') as $p)
                        <tr>
                            <td><a href="{{ route('console.passenger', $p) }}">{{ $p->name?->full_name ?? 'Passenger #'.$p->id }}</a> <span class="muted mono">#{{ $p->id }}</span></td>
                            <td class="mono">{{ $p->destination_icao }}</td>
                            <td><span class="pill">{{ $p->status }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
