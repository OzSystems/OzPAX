@extends('console.layout')

@php
    $name = $passenger->name?->full_name ?? 'Passenger #'.$passenger->id;
    $place = fn (?string $icao) => $icao === null ? '—' : $icao.(isset($airportNames[$icao]) ? ' · '.$airportNames[$icao] : '');
    $statusTone = ['completed' => 'good', 'stranded' => 'bad', 'boarded' => 'warn', 'cancelled' => 'quiet'][$passenger->status] ?? '';
@endphp

@section('title', $name)
@section('crumbs', 'Passenger #'.$passenger->id)
@section('heading', $name)
@section('lede', $origin.' → '.$passenger->destination_icao)

@section('content')
    <div class="grid">
        <div class="card stat"><div class="label">Status</div><div class="value"><span class="pill {{ $statusTone }}">{{ $passenger->status }}</span></div></div>
        <div class="card stat"><div class="label">Started at</div><div class="value">{{ $origin }}</div><div class="muted">{{ $airportNames[$origin] ?? '' }}</div></div>
        <div class="card stat"><div class="label">Going to</div><div class="value">{{ $passenger->destination_icao }}</div><div class="muted">{{ $airportNames[$passenger->destination_icao] ?? '' }}</div></div>
        <div class="card stat"><div class="label">{{ $passenger->status === 'boarded' ? 'Boarded at' : 'Now at' }}</div><div class="value">{{ $passenger->current_icao }}</div></div>
        <div class="card stat"><div class="label">Flights taken</div><div class="value">{{ $history->count() }} <span class="muted" style="font-size:14px">of {{ config('passengers.max_hops') }} at most</span></div></div>
        <div class="card stat"><div class="label">Expires</div><div class="value" style="font-size:15px">{{ $passenger->expires_at?->format('j M H:i') }}Z</div></div>
    </div>

    <p><a href="{{ route('live') }}#passenger={{ $passenger->id }}">Show on the live map</a></p>

    @if ($options)
        <h2>Where they’d fly next</h2>
        <p class="muted">
            In boarding’s order of choice, as if a flight to each stop were on the ground at {{ $options['current'] }} at once: a stop with a direct route on ({{ $options['min_connection_flights'] }}+ flights their way) first, the likeliest direct flight on winning; then stops needing two more flights, by every way on from them. A flight straight to {{ $options['destination'] }} beats them all.
            Waiting for one is {{ $options['direct']['chance'] }}% likely ({{ $options['direct']['flights'] }} flown their way in 8 weeks) - a stop is only taken if it’s likelier.
        </p>
        @if ($options['connections_blocked'])
            <div class="card">{{ $options['connections_blocked'] }}</div>
        @elseif ($options['vias'] === [])
            <div class="card empty">No stop on the network gets them closer with a way on to {{ $options['destination'] }}.</div>
        @else
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th class="num">Choice</th><th>Stop</th><th class="num">More flights</th>
                            <th class="num">Direct on</th><th class="num">Every way on</th><th class="num">From here</th><th>Routes</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($options['vias'] as $via)
                            <tr>
                                <td class="num"><strong>{{ $via['choice'] }}</strong></td>
                                <td class="mono"><strong>{{ $via['icao'] }}</strong> <span class="muted">T{{ $via['tier'] ?? '–' }}</span></td>
                                <td class="num">{{ $via['flights_after'] }}</td>
                                <td class="num">{{ $via['direct_on_chance'] !== null ? $via['direct_on_chance'].'%' : '–' }}</td>
                                <td class="num">{{ $via['onward_chance'] }}%</td>
                                <td class="num">{{ $via['chance'] }}%</td>
                                <td class="mono">
                                    @if ($via['direct_on'])
                                        <div class="{{ $via['direct_onward'] ? '' : 'muted' }}">→ {{ $options['destination'] }} ({{ $via['first_leg'] }} · {{ $via['direct_on']['flights'] }}) {{ $via['direct_on']['chance'] }}%</div>
                                    @endif
                                    @foreach ($via['then'] as $then)
                                        <div>→ {{ $then['icao'] }} → {{ $options['destination'] }} ({{ $via['first_leg'] }} · {{ $then['leg'] }} · {{ $then['last_leg'] }}) {{ $then['chance'] }}%</div>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="muted">“Direct on” ranks the stops with one more flight; “every way on” ranks the rest and breaks ties. “From here” includes the flight to the stop. Routes show each way on with flights flown per leg and its chance on its own.</p>
        @endif
    @endif

    <h2>Timeline</h2>
    <p class="muted">Every boarding lock at the airport while they were waiting there, and their own decision at each. Flights passed on for the same reason in a row are folded into one line. Times are UTC.</p>

    @if ($timeline->isEmpty())
        <div class="card empty">Nothing recorded.</div>
    @else
        <div class="card">
            <ol class="timeline">
                @foreach ($timeline as $row)
                    <li class="{{ $row['kind'] }}">
                        <div class="when">
                            {{ $row['at']?->format('j M H:i:s') }}
                            @if ($row['repeats'] !== [])
                                – {{ end($row['repeats'])['at']?->format('j M H:i:s') }}
                            @endif
                        </div>
                        <div class="what">
                            @if ($row['repeats'] !== [])
                                <strong>{{ count($row['repeats']) + 1 }} flights passed on:</strong>
                                {{ \Illuminate\Support\Str::after($row['text'], '. ') }}
                            @else
                                {{ $row['text'] }}
                            @endif
                            @if (! empty($row['decision_id']))
                                <a href="{{ route('console.decision', [$row['decision_id'], 'passenger' => $passenger->id]) }}">details</a>
                            @endif
                        </div>
                        @if ($row['repeats'] !== [])
                            <details>
                                <summary>Show the flights</summary>
                                <div class="mono">
                                    @foreach ([$row, ...$row['repeats']] as $r)
                                        <div>{{ $r['at']?->format('j M H:i') }} · <a href="{{ route('console.decision', [$r['decision_id'], 'passenger' => $passenger->id]) }}">{{ $r['callsign'] }}</a></div>
                                    @endforeach
                                </div>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>
    @endif
@endsection
