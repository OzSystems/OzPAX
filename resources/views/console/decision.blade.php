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

    <h2>What the waiting passengers decided</h2>
    <p class="muted">Passengers with the same destination and the same number of flights already taken always decide alike, so they are shown together.</p>
    @if ($groups->isEmpty())
        <div class="card empty">Nobody was waiting.</div>
    @else
        <div class="table-scroll">
            <table>
                <thead><tr><th>Going to</th><th class="num">Flown</th><th class="num">Passengers</th><th>Decision</th><th>Why</th><th>Onward scores</th></tr></thead>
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
                                    <div>{{ $callsigns[$s['session_id']] ?? '#'.$s['session_id'] }}: {{ $s['score'] === 'farther' ? 'lands farther away' : $s['score'] }}</div>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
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
