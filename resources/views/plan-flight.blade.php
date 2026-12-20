@extends('layouts.dashboard')

@section('title', 'Plan a flight')
@section('heading', 'Plan a flight')
@section('lede')Pick where you'd like to go, or leave it open. OzPax works out which flights would carry the most of the passengers waiting right now, by the same rules they use to choose a flight.@endsection

@push('head')
    <style>
        form.plan { margin-top: 28px; display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px 16px; align-items: end; background: var(--card); border: 1px solid var(--rule); border-radius: 12px; padding: 18px; }
        form.plan label { display: grid; gap: 4px; font-size: 13.5px; font-weight: 600; color: var(--muted); }
        form.plan input { width: 100%; min-width: 0; font: 500 16px var(--sans); color: var(--ink); padding: 9px 12px; border: 1px solid var(--rule); border-radius: 8px; background: var(--bg); text-transform: uppercase; }
        form.plan input::placeholder { text-transform: none; color: #A0A8B8; }
        form.plan button { font: 700 15px var(--sans); padding: 11px 18px; border: 0; border-radius: 8px; background: var(--accent); color: #fff; cursor: pointer; }
        form.plan button:hover { background: #B8390A; }
        .hint { margin: 10px 0 0; font-size: 14px; color: var(--muted); }
        .errors { margin-top: 16px; color: var(--accent); font-size: 14.5px; }

        .route { font-weight: 700; color: var(--ink); white-space: nowrap; }
        .pax { font-weight: 700; color: var(--accent); font-size: 17px; }
        .best td { background: #FFF6F1; }
        .empty-state { margin-top: 24px; max-width: none; padding: 22px; border-radius: 12px; }
    </style>
@endpush

@php $n = fn ($v) => number_format((float) $v); @endphp

@section('content')
    <form class="plan" method="get" action="{{ route('plan-flight') }}">
        <label>Departure
            <input name="dep" value="{{ $input['dep'] }}" placeholder="Any, e.g. YSSY" maxlength="4" autocomplete="off">
        </label>
        <label>Arrival
            <input name="arr" value="{{ $input['arr'] }}" placeholder="Any, e.g. YMML" maxlength="4" autocomplete="off">
        </label>
        <label>Aircraft type
            <input name="aircraft" value="{{ $input['aircraft'] }}" placeholder="e.g. B738" maxlength="4" list="aircraft-types" autocomplete="off">
        </label>
        <label>Longest flight (nm)
            <input name="max_nm" type="number" min="50" max="10000" step="50" value="{{ $input['max_nm'] }}" placeholder="No limit">
        </label>
        <button type="submit">Find flights</button>
        <datalist id="aircraft-types">
            @foreach ($aircraftTypes as $type)
                <option value="{{ $type->icao_type }}">{{ $type->name }} &middot; {{ $type->max_pax }} seats</option>
            @endforeach
        </datalist>
    </form>

    @if ($errors->any())
        <div class="errors" role="alert">Check the form: airports are ICAO codes (like YSSY), the aircraft is an ICAO type (like B738), and the longest flight is 50 to 10,000 nm.</div>
    @endif

    @if ($plan !== null)
        @php
            $seatsText = $plan['aircraft'] ? $plan['aircraft']->name.', '.$n($plan['seats']).' seats' : ($input['aircraft'] ? $input['aircraft'].' is not one we know, so '.$n($plan['seats']).' seats are assumed' : $n($plan['seats']).' seats assumed - pick an aircraft type for your own figure');
        @endphp

        <h2>Suggested flights</h2>
        <p class="sub">
            {{ $seatsText }}.
            @foreach ($rerouted as $end => $icao)
                {{ $input[$end] }} flies as {{ $icao }}, the nearest international destination.
            @endforeach
        </p>

        @if ($plan['routes'] === [])
            <div class="empty-state">
                @if ($input['dep'])
                    Nobody waiting at {{ $rerouted['dep'] ?? $input['dep'] }} would board a flight {{ $input['arr'] ? 'to '.($rerouted['arr'] ?? $input['arr']) : 'within that distance' }} right now. Try leaving the arrival open, or another departure.
                @else
                    No flight carries any waiting passengers{{ $input['max_nm'] ? ' within '.$n($input['max_nm']).' nm' : '' }}{{ $input['arr'] ? ' to '.($rerouted['arr'] ?? $input['arr']) : '' }} right now.
                @endif
            </div>
        @else
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Route</th>
                            <th class="num">Passengers</th>
                            <th class="num">Flying there</th>
                            <th class="num">Connecting</th>
                            <th>Connecting on to</th>
                            <th class="num">Distance</th>
                            <th class="num">Flown in 8 weeks</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($plan['routes'] as $i => $route)
                            <tr @if ($i === 0 && $route['estimate'] > 0) class="best" @endif>
                                <td><span class="route">{{ $route['dep'] }} &rarr; {{ $route['arr'] }}</span><small>{{ $route['dep_name'] ?? '' }}{{ $route['dep_name'] && $route['arr_name'] ? ' – ' : '' }}{{ $route['arr_name'] ?? '' }}</small></td>
                                <td class="num"><span class="pax">{{ $n($route['estimate']) }}</span><small>of {{ $n($plan['seats']) }} seats</small></td>
                                <td class="num">{{ $n($route['direct']) }}</td>
                                <td class="num">{{ $n($route['connecting']) }}</td>
                                <td>{{ $route['vias'] === [] ? '—' : collect($route['vias'])->map(fn ($count, $icao) => $icao.' ('.$n($count).')')->implode(', ') }}</td>
                                <td class="num">{{ $route['distance_nm'] !== null ? $n($route['distance_nm']).' nm' : '—' }}</td>
                                <td class="num">{{ $n($route['flown_8w']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <p class="hint">An estimate for boarding now, as if yours were the only flight boarding there. Passengers choose when your doors close (on pushback, or near your filed departure time), so other pilots parked at the same airport may take some of them. File the same departure and arrival in your flight plan.</p>
    @endif
@endsection
