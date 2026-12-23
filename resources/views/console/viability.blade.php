@extends('console.layout')

@php
    $verdictLabels = ['viable' => 'Can get there', 'at_risk' => 'At risk', 'not_viable' => 'Can’t get there'];
    $verdictPills = ['viable' => 'good', 'at_risk' => 'warn', 'not_viable' => 'bad'];
    // Can get there, by how many flights: a shade of green each (the bar and the reasons)
    $stages = [
        'direct' => ['label' => 'Straight there', 'reasons' => ['direct', 'final_flight']],
        'one_stop' => ['label' => 'One stop', 'reasons' => ['connection']],
        'two_stops' => ['label' => 'Two stops', 'reasons' => ['two_stops']],
    ];
    $stageOf = ['direct' => 'direct', 'final_flight' => 'direct', 'connection' => 'one_stop', 'two_stops' => 'two_stops'];
    $barParts = [];
    foreach ($stages as $stage => $info) {
        $barParts[] = ['class' => 'stage-'.$stage, 'label' => $info['label'], 'n' => array_sum(array_intersect_key($report['reasons'], array_flip($info['reasons'])))];
    }
    $barParts[] = ['class' => 'warn', 'label' => 'At risk', 'n' => $report['verdicts']['at_risk']];
    $barParts[] = ['class' => 'bad', 'label' => 'Can’t get there', 'n' => $report['verdicts']['not_viable']];
    $ruledOutLabels = [
        'international' => 'International airport',
        'below_hop_tier' => 'Too quiet to connect at (below Tier '.$report['rules']['hop_min_tier'].')',
        'weak_leg' => 'First leg flown too rarely (under '.$report['rules']['min_connection_flights'].' their way)',
        'farther' => 'Farther from their destination',
        'no_onward_route' => 'No onward route from the stop',
        'direct_likelier' => 'Waiting for a direct flight is likelier',
    ];
    $rules = $report['rules'];
@endphp

@section('title', 'Itinerary viability')
@section('crumbs', 'Itinerary viability')
@section('heading', 'Itinerary viability')
@section('lede', 'Every waiting and boarded passenger, checked against today’s rules and the last 8 weeks of flights: can they still get where they’re going? Worked out '.$report['generated_at']->format('j M H:i').' UTC.')

@section('content')
    @if ($report['total'] === 0)
        <div class="card"><p class="muted">No passengers are waiting or boarded.</p></div>
    @else
        <div class="grid">
            <div class="stat card"><div class="label">Itineraries under way</div><div class="value">{{ number_format($report['total']) }}</div><div class="muted">{{ number_format($report['trips']) }} distinct trips</div></div>
            @foreach ($report['verdicts'] as $verdict => $n)
                <div class="stat card">
                    <div class="label"><span class="pill {{ $verdictPills[$verdict] }}">{{ $verdictLabels[$verdict] }}</span></div>
                    <div class="value">{{ $report['share'][$verdict] }}%</div>
                    <div class="muted">{{ number_format($n) }} passengers</div>
                </div>
            @endforeach
        </div>

        <div class="viability-bar" role="img" aria-label="@foreach ($barParts as $part){{ $part['label'] }} {{ $report['total'] > 0 ? round($part['n'] / $report['total'] * 100, 1) : 0 }}%@if (! $loop->last), @endif @endforeach">
            @foreach ($barParts as $part)
                @if ($part['n'] > 0)
                    <span class="{{ $part['class'] }}" style="flex: {{ $part['n'] }}" title="{{ $part['label'] }}: {{ number_format($part['n']) }}"></span>
                @endif
            @endforeach
        </div>
        <div class="bar-key">
            @foreach ($barParts as $part)
                <span><i class="{{ $part['class'] }}"></i>{{ $part['label'] }} · {{ number_format($part['n']) }} ({{ $report['total'] > 0 ? round($part['n'] / $report['total'] * 100, 1) : 0 }}%)</span>
            @endforeach
        </div>

        @if ($report['generator_disagrees_recent'] > 0 || $report['recent_failures'] > 0)
            <div class="card notice">
                <strong>New itineraries are failing.</strong>
                {{ number_format($report['recent_failures']) }} passengers generated in the last {{ $report['recent_hours'] }} hours can’t get there,
                and {{ number_format($report['generator_disagrees_recent']) }} new passengers (failing or at risk) are on trips the generator wouldn’t make under today’s rules.
                @if ($report['generator_disagrees_recent'] > 0)
                    The generator is most likely running old code: the queue worker keeps the code it started with, and the deploy doesn’t restart it.
                    Run <span class="mono">php artisan queue:restart</span> on the server, then clear and regenerate.
                @endif
                @if ($report['newest_failure'])
                    <span class="muted">Newest failing itinerary generated {{ $report['newest_failure']->format('j M H:i') }} UTC.</span>
                @endif
            </div>
        @elseif ($report['generator_disagrees'] > 0)
            <p class="muted">{{ number_format($report['generator_disagrees']) }} failing passengers are on trips the generator wouldn’t make today, all generated more than {{ $report['recent_hours'] }} hours ago: under older rules, or before the traffic changed.</p>
        @endif

        <h2>Chance of getting there</h2>
        <p class="muted">Each passenger’s chance of reaching their destination before they give up ({{ config('passengers.expiry_days') }} days), counting every way: waiting for a direct flight, and flying to any stop - each counting every way on from it. A leg’s chance comes from how often it was flown their way in the last 8 weeks.</p>
        <div class="grid">
            <div class="stat card"><div class="label">Average</div><div class="value">{{ $report['average_chance'] }}%</div><div class="muted">across every passenger</div></div>
            @foreach (\App\Services\ItineraryViability::CHANCE_BANDS as $floor => $label)
                @php $inBand = $report['chance_bands'][$floor] ?? 0; @endphp
                <div class="stat card">
                    <div class="label"><span class="pill {{ $floor >= 90 ? 'stage-direct' : ($floor >= 70 ? 'stage-one_stop' : ($floor >= 40 ? 'warn' : 'bad')) }}">{{ $label }}</span></div>
                    <div class="value">{{ $report['total'] > 0 ? round($inBand / $report['total'] * 100, 1) : 0 }}%</div>
                    <div class="muted">{{ number_format($inBand) }} passengers</div>
                </div>
            @endforeach
        </div>

        @php
            $countdown = $report['countdown'];
            $waitingTotal = array_sum(array_map('array_sum', $countdown));
        @endphp
        <h2>Days until stranded</h2>
        <p class="muted">Waiting passengers by how long they have left before they’re stranded: {{ config('passengers.expiry_days') }} days without a flight, starting again each time they land. Boarded passengers aren’t counted, as they start again when their flight lands.</p>
        @if ($waitingTotal === 0)
            <p class="muted">No passengers are waiting.</p>
        @else
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Time left</th>
                            @foreach ($verdictLabels as $verdict => $label)
                                <th class="num"><span class="pill {{ $verdictPills[$verdict] }}">{{ $label }}</span></th>
                            @endforeach
                            <th class="num">Waiting</th>
                            <th class="num">Share</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['countdown_labels'] as $bucket => $label)
                            @php $row = $countdown[$bucket]; $rowTotal = array_sum($row); @endphp
                            @continue($bucket === 'overdue' && $rowTotal === 0)
                            <tr>
                                <td><strong>{{ $label }}</strong></td>
                                @foreach (array_keys($verdictLabels) as $verdict)
                                    <td class="num">{{ number_format($row[$verdict]) }}</td>
                                @endforeach
                                <td class="num"><strong>{{ number_format($rowTotal) }}</strong></td>
                                <td class="num">{{ round($rowTotal / $waitingTotal * 100, 1) }}%</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <h3>Top routes running out of time</h3>
            <p class="muted">The {{ \App\Services\ItineraryViability::COUNTDOWN_TOP_ROUTES }} routes with the most waiting passengers in each of the first {{ count($report['countdown_routes']) }} days. Click one to open a random passenger on it, with their options on the live map.</p>
            <div class="table-scroll">
                <table class="countdown-routes">
                    <thead>
                        <tr>
                            <th>Time left</th>
                            @foreach ($verdictLabels as $verdict => $label)
                                <th><span class="pill {{ $verdictPills[$verdict] }}">{{ $label }}</span></th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['countdown_routes'] as $days => $byVerdict)
                            <tr>
                                <td><strong>{{ $report['countdown_labels'][$days] }}</strong></td>
                                @foreach (array_keys($verdictLabels) as $verdict)
                                    <td>
                                        @forelse ($byVerdict[$verdict] as $route)
                                            <div>
                                                <a class="mono" href="{{ route('console.viability.passenger', ['from' => $route['from'], 'to' => $route['destination'], 'days' => $days]) }}" target="_blank" rel="noopener">{{ $route['from'] }} → {{ $route['destination'] }}</a>
                                                <span class="muted">· {{ number_format($route['passengers']) }}</span>
                                            </div>
                                        @empty
                                            <span class="muted">None</span>
                                        @endforelse
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h2>Why</h2>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Reason</th><th></th><th class="num">Passengers</th><th class="num">Share</th><th class="num">Average chance</th></tr></thead>
                <tbody>
                    @foreach ($report['reasons'] as $reason => $n)
                        @php $verdict = in_array($reason, ['direct', 'connection', 'two_stops', 'final_flight'], true) ? 'viable' : ($reason === 'thin_direct' ? 'at_risk' : 'not_viable'); @endphp
                        <tr>
                            <td><strong>{{ \App\Services\ItineraryViability::REASONS[$reason] }}</strong><div class="muted reason-detail">{{ \App\Services\ItineraryViability::explain($reason) }}</div></td>
                            <td><span class="pill {{ isset($stageOf[$reason]) ? 'stage-'.$stageOf[$reason] : $verdictPills[$verdict] }}">{{ isset($stageOf[$reason]) ? $stages[$stageOf[$reason]]['label'] : $verdictLabels[$verdict] }}</span></td>
                            <td class="num">{{ number_format($n) }}</td>
                            <td class="num">{{ round($n / $report['total'] * 100, 1) }}%</td>
                            <td class="num">{{ $report['chance_by_reason'][$reason] ?? 0 }}%</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @foreach (['connection' => 'One stop', 'two_stops' => 'Two stops'] as $kind => $heading)
            @php $section = $report['routes'][$kind]; @endphp
            <h2>{{ $heading }}</h2>
            @if ($section['trips'] === 0)
                <p class="muted">No passenger’s best way there needs {{ strtolower($heading) }}.</p>
            @else
                <div class="grid">
                    <div class="stat card"><div class="label">Passengers</div><div class="value">{{ number_format($section['passengers']) }}</div><div class="muted">{{ $report['total'] > 0 ? round($section['passengers'] / $report['total'] * 100, 1) : 0 }}% of all</div></div>
                    <div class="stat card"><div class="label">Distinct trips</div><div class="value">{{ number_format($section['trips']) }}</div></div>
                    <div class="stat card"><div class="label">Average chance of getting there</div><div class="value">{{ $section['average_chance'] }}%</div><div class="muted">by each trip’s best route</div></div>
                </div>
                <p class="muted">The {{ count($section['top']) }} biggest trips, each with the best route boarding would take: fewest flights first, then the likeliest. The chance is of getting there through that stop, counting every way on from it (each listed with its own chance): at least one of them getting a flight on every leg within {{ config('passengers.expiry_days') }} days, from flights their way in the last 8 weeks.</p>
                <div class="table-scroll">
                    <table>
                        <thead>
                            <tr>
                                <th>Trip</th>
                                <th>Best route</th>
                                <th>Flights on each leg</th>
                                <th class="num">Chance (every way on)</th>
                                <th>Every way on from the stop</th>
                                <th class="num">Routes</th>
                                <th class="num">Passengers</th>
                                <th>Example</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($section['top'] as $row)
                                <tr>
                                    <td class="mono"><strong>{{ $row['from'] }} → {{ $row['destination'] }}</strong></td>
                                    <td class="mono">{{ implode(' → ', $row['route']) }}</td>
                                    <td class="mono">{{ implode(' · ', $row['legs']) }}</td>
                                    <td class="num"><span class="pill {{ $row['chance'] >= 70 ? 'good' : ($row['chance'] >= 40 ? 'warn' : 'bad') }}">{{ $row['chance'] }}%</span></td>
                                    <td>
                                        @foreach ($row['ways'] as $way)
                                            <div class="{{ $way['weak'] ? 'muted' : '' }}">{{ $way['route'] }} <span class="mono">({{ implode(' · ', $way['flights']) }})</span> · {{ $way['chance'] }}%@if ($way['weak']) <span class="muted">rarely flown</span>@endif</div>
                                        @endforeach
                                    </td>
                                    <td class="num">{{ $row['options'] }}</td>
                                    <td class="num">{{ number_format($row['passengers']) }}@if ($row['boarded'] > 0) <span class="muted">({{ $row['boarded'] }} boarded)</span>@endif</td>
                                    <td><a href="{{ route('console.passenger', $row['sample_id']) }}">#{{ $row['sample_id'] }}</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endforeach

        <h2>By status</h2>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Status</th>@foreach ($verdictLabels as $label)<th class="num">{{ $label }}</th>@endforeach<th class="num">Total</th></tr></thead>
                <tbody>
                    @foreach ($report['by_status'] as $status => $counts)
                        <tr>
                            <td><strong>{{ ucfirst($status) }}</strong></td>
                            @foreach (array_keys($verdictLabels) as $verdict)
                                <td class="num">{{ number_format($counts[$verdict] ?? 0) }}</td>
                            @endforeach
                            <td class="num">{{ number_format(array_sum($counts)) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="muted">Boarded passengers are judged from where their flight lands, with that flight counted.</p>

        @if ($report['failing_pairs'] !== [])
            <h2>Trips that fail or are at risk</h2>
            <p class="muted">The {{ count($report['failing_pairs']) }} biggest, by passengers. Flights are counted in the last 8 weeks, their way unless marked otherwise. “Stops from here” is every airport flown to from where they are, with the rule that ruled each out.</p>
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Trip</th>
                            <th>Why</th>
                            <th class="num">Passengers</th>
                            <th class="num">Direct their way</th>
                            <th class="num">Other way</th>
                            <th>Stops from here</th>
                            <th>Newest</th>
                            <th>Example</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['failing_pairs'] as $pair)
                            <tr>
                                <td class="mono"><strong>{{ $pair['from'] }} → {{ $pair['destination'] }}</strong></td>
                                <td><span class="pill {{ $verdictPills[$pair['verdict']] }}" title="{{ \App\Services\ItineraryViability::explain($pair['reason']) }}">{{ \App\Services\ItineraryViability::REASONS[$pair['reason']] }}</span></td>
                                <td class="num">{{ number_format($pair['passengers']) }}@if ($pair['recent'] > 0) <span class="pill warn" title="Generated in the last {{ $report['recent_hours'] }} hours">{{ $pair['recent'] }} new</span>@endif</td>
                                <td class="num">{{ $pair['direct'] }}</td>
                                <td class="num">{{ $pair['other_way'] }}</td>
                                <td>
                                    @forelse ($pair['ruled_out'] as $why => $stops)
                                        <div>{{ $stops }} · {{ $ruledOutLabels[$why] ?? $why }}</div>
                                    @empty
                                        <span class="muted">@if (in_array($pair['reason'], ['out_of_flights', 'tier1_no_direct'], true)) not considered @else none flown to @endif</span>
                                    @endforelse
                                </td>
                                <td class="muted">{{ $pair['newest'] ? \Illuminate\Support\Carbon::parse($pair['newest'])->format('j M H:i') : '' }}</td>
                                <td><a href="{{ route('console.passenger', $pair['sample_id']) }}">#{{ $pair['sample_id'] }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="split">
            @if ($report['failing_airports'] !== [])
                <div>
                    <h2>Where they’re stuck</h2>
                    <div class="table-scroll">
                        <table>
                            <thead><tr><th>Airport</th><th class="num">Tier</th><th class="num">Passengers</th></tr></thead>
                            <tbody>
                                @foreach ($report['failing_airports'] as $airport)
                                    <tr>
                                        <td><span class="mono"><strong>{{ $airport['icao'] }}</strong></span> <span class="muted">{{ $airport['name'] }}</span></td>
                                        <td class="num">{{ $airport['tier'] ?? '–' }}</td>
                                        <td class="num">{{ number_format($airport['passengers']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            @if ($report['ruled_out'] !== [])
                <div>
                    <h2>Rules that ruled stops out</h2>
                    <p class="muted">Failing or at-risk passengers with at least one stop ruled out by each rule.</p>
                    <div class="table-scroll">
                        <table>
                            <thead><tr><th>Rule</th><th class="num">Passengers</th></tr></thead>
                            <tbody>
                                @foreach ($report['ruled_out'] as $why => $n)
                                    <tr><td>{{ $ruledOutLabels[$why] ?? $why }}</td><td class="num">{{ number_format($n) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>
    @endif

    <h2>Rules checked</h2>
    <div class="card">
        <ul class="rules">
            <li>At most <strong>{{ $rules['max_hops'] }}</strong> flights per trip.</li>
            <li>A direct route counts once flown at least <strong>{{ $rules['min_direct_flights'] }}</strong> times the passenger’s way.</li>
            <li>A stop counts when both legs are flown at least <strong>{{ $rules['min_connection_flights'] }}</strong> times the passenger’s way, it’s Tier {{ $rules['hop_min_tier'] }} or busier, not international, and closer to the destination than the airport before it.</li>
            <li>Tier 1 to Tier 1, or a direct route flown <strong>{{ $rules['direct_flight_threshold'] }}</strong>+ times, waits for a direct flight.</li>
            <li>Of the flights on the ground, a passenger takes the one needing the fewest flights after it (a stop with a direct route on beats one needing another stop), then the one likeliest to get them there - and only connects if that beats waiting for a direct flight.</li>
        </ul>
    </div>

    <style>
        .viability-bar { display: flex; height: 14px; border-radius: 999px; overflow: hidden; margin: 14px 0 6px; background: var(--rule); }
        .viability-bar span.stage-direct, .bar-key i.stage-direct { background: #14532d; }
        .viability-bar span.stage-one_stop, .bar-key i.stage-one_stop { background: #2f9e5b; }
        .viability-bar span.stage-two_stops, .bar-key i.stage-two_stops { background: #86d9a4; }
        .bar-key i.warn { background: var(--warn); }
        .bar-key i.bad { background: var(--bad); }
        .bar-key { display: flex; flex-wrap: wrap; gap: 6px 18px; font-size: 13px; color: var(--muted); margin-bottom: 8px; }
        .bar-key i { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 6px; vertical-align: -1px; }
        .pill.stage-direct { background: #14532d; color: #fff; }
        .pill.stage-one_stop { background: #2f9e5b; color: #fff; }
        .pill.stage-two_stops { background: #c9f0d6; color: #14532d; }
        .viability-bar span.warn { background: var(--warn); }
        .viability-bar span.bad { background: var(--bad); }
        .notice { margin-top: 14px; border-color: #f2c9c4; background: #fdf4f3; line-height: 1.55; }
        .split { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .reason-detail { font-size: 13px; line-height: 1.45; margin-top: 2px; max-width: 70ch; }
        .rules { margin: 0; padding-left: 18px; line-height: 1.7; }
        @media (max-width: 800px) { .split { grid-template-columns: 1fr; } }
    </style>
@endsection
