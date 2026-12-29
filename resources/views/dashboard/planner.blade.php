{{-- The planner's form and, once asked, its suggested flights. Swapped in place by public/js/dashboard.js. --}}
@php $n = fn ($v) => number_format((float) $v); @endphp

<p class="sub">{{ $n($waiting) }} {{ Str::plural('passenger', $waiting) }} waiting. Find the flight that carries the most of them{{ $fromLast ? ', starting from where you '.($flying ? 'land' : 'last landed') : '' }}.</p>
<form method="get" action="{{ route('dashboard') }}">
    <label>From
        <input name="dep" value="{{ $input['dep'] }}" placeholder="Any airport" maxlength="4" autocomplete="off">
    </label>
    <label>To
        <input name="arr" value="{{ $input['arr'] }}" placeholder="Any airport" maxlength="4" autocomplete="off">
    </label>
    <label>Aircraft
        <input name="aircraft" value="{{ $input['aircraft'] }}" placeholder="e.g. B738" maxlength="4" list="aircraft-types" autocomplete="off">
    </label>
    <label>Longest flight (nm)
        <input name="max_nm" type="number" min="50" max="10000" value="{{ $input['max_nm'] }}" placeholder="No limit">
    </label>
    <button type="submit">Find flights</button>
    <datalist id="aircraft-types">
        @foreach ($aircraftTypes as $type)
            <option value="{{ $type->icao_type }}">{{ $type->name }} &middot; {{ $type->max_pax }} seats</option>
        @endforeach
    </datalist>
</form>

@if ($invalid)
    <p class="plan-error" role="alert">Check the form: airports are ICAO codes (like YSSY), the aircraft is an ICAO type (like B738), and the longest flight is 50 to 10,000 nm.</p>
@endif

@if ($plan !== null)
    <div class="plan-results">
        <h3 tabindex="-1">Suggested flights</h3>
        <p class="sub">
            {{ $plan['aircraft'] ? $plan['aircraft']->name.', '.$n($plan['seats']).' seats' : ($input['aircraft'] ? $input['aircraft'].' is not one we know, so '.$n($plan['seats']).' seats are assumed' : $n($plan['seats']).' seats assumed - pick an aircraft type for your own figure') }}.
            @if ($plan['range_nm'] !== null)
                Only flights within its range of about {{ $n($plan['range_nm']) }} nm are shown.
            @endif
            @foreach ($rerouted as $end => $icao)
                {{ $input[$end] }} flies as {{ $icao }}, the nearest international destination.
            @endforeach
        </p>

        @if ($plan['routes'] === [])
            <p class="none">
                @if ($plan['too_far_nm'] !== null)
                    {{ $rerouted['dep'] ?? $input['dep'] }} to {{ $rerouted['arr'] ?? $input['arr'] }} is {{ $n($plan['too_far_nm']) }} nm, too far for the {{ $plan['aircraft']?->name ?? $input['aircraft'] }}. Try leaving the arrival open, or another aircraft.
                @elseif ($input['dep'])
                    Nobody waiting at {{ $rerouted['dep'] ?? $input['dep'] }} would board a flight {{ $input['arr'] ? 'to '.($rerouted['arr'] ?? $input['arr']) : 'within that distance' }} right now. Try leaving the arrival open, or another departure.
                @else
                    No flight carries any waiting passengers{{ $input['max_nm'] ? ' within '.$n($input['max_nm']).' nm' : '' }}{{ $input['arr'] ? ' to '.($rerouted['arr'] ?? $input['arr']) : '' }} right now.
                @endif
            </p>
        @else
            <ul class="flights">
                @foreach ($plan['routes'] as $i => $route)
                    <li @if ($i === 0 && $route['estimate'] > 0) class="best" @endif>
                        <div><strong>{{ $route['dep'] }} &rarr; {{ $route['arr'] }}</strong><small>{{ collect([$route['dep_name'], $route['arr_name']])->filter()->implode(' to ') }}</small></div>
                        <div>{{ $n($route['direct']) }} going there<small>{{ $n($route['connecting']) }} connecting{{ $route['vias'] === [] ? '' : ' to '.collect($route['vias'])->map(fn ($count, $icao) => $icao.' ('.$n($count).')')->implode(', ') }}</small></div>
                        <div class="when">{{ $route['distance_nm'] !== null ? $n($route['distance_nm']).' nm' : '—' }}<small>flown {{ $n($route['flown_8w']) }} {{ Str::plural('time', $route['flown_8w']) }} in 8 weeks</small></div>
                        <div class="pax"><strong>{{ $n($route['estimate']) }}</strong><small>of {{ $n($plan['seats']) }} seats</small></div>
                    </li>
                @endforeach
            </ul>
        @endif

        <p class="hint">An estimate for boarding now, as if yours were the only flight boarding there. Passengers choose when your doors close (on pushback, or near your filed departure time), so other pilots parked at the same airport may take some of them. File the same departure and arrival in your flight plan.</p>
    </div>
@endif
