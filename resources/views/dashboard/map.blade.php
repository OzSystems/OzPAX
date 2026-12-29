{{-- The airports this pilot flew to in Australian airspace and the routes between them (App\Services\RouteMap). Drawn at
     true positions here; public/js/route-map.js spreads crowded airports, adds the labels and zooms. --}}
@php
    $most = max(1, collect($map['routes'])->max('flights'));
    $v = $map['view'];
    $unit = $v['w'] / 1100;
@endphp
<figure class="route-map" data-route-map>
    <div class="map-frame">
        <svg viewBox="{{ $v['x'] }} {{ $v['y'] }} {{ $v['w'] }} {{ $v['h'] }}" style="--shape: {{ round($v['w'] / $v['h'], 3) }}" role="img" aria-label="Map of Australian airspace with {{ count($map['airports']) }} {{ Str::plural('airport', count($map['airports'])) }} on {{ count($map['routes']) }} {{ Str::plural('route', count($map['routes'])) }}">
            <use href="{{ asset('images/australia-airspace.svg') }}?v={{ filemtime(public_path('images/australia-airspace.svg')) }}#map" />
            @foreach ($map['routes'] as $route)
                @php(['from' => $a, 'to' => $b] = $route)
                <g class="route" data-ends="{{ implode(' ', $route['ends']) }}" data-line="{{ $a['x'] }} {{ $a['y'] }} {{ $b['x'] }} {{ $b['y'] }}">
                    <title>{{ implode(' – ', $route['ends']) }}: {{ $route['flights'] }} {{ Str::plural('flight', $route['flights']) }}, {{ number_format($route['pax']) }} {{ Str::plural('passenger', $route['pax']) }}</title>
                    <path class="route-hit" d="M{{ $a['x'] }} {{ $a['y'] }}L{{ $b['x'] }} {{ $b['y'] }}" />
                    <path class="route-line" d="M{{ $a['x'] }} {{ $a['y'] }}L{{ $b['x'] }} {{ $b['y'] }}" stroke-width="{{ round(1.4 + 2 * ($route['flights'] - 1) / max(4, $most - 1), 1) }}" />
                </g>
            @endforeach
            <g class="map-labels" aria-hidden="true"></g>
            @foreach ($map['airports'] as $a)
                <circle class="stop" data-icao="{{ $a['icao'] }}" data-r="{{ $a['r'] }}" cx="{{ $a['x'] }}" cy="{{ $a['y'] }}" r="{{ round($a['r'] * $unit, 2) }}"><title>{{ $a['icao'] }}{{ $a['name'] ? ' '.$a['name'] : '' }}: {{ $a['visits'] }} {{ Str::plural('visit', $a['visits']) }} on {{ $a['routes'] }} {{ Str::plural('route', $a['routes']) }}</title></circle>
            @endforeach
        </svg>
    </div>
    <figcaption>
        <span><b>{{ count($map['airports']) }}</b> {{ Str::plural('airport', count($map['airports'])) }}</span>
        <span><b>{{ count($map['routes']) }}</b> {{ Str::plural('route', count($map['routes'])) }}</span>
        <span class="map-key">Bigger dots and thicker lines are flown more{{ $map['overseas'] ? '. Lines off the edge go overseas' : '' }}<span data-spread hidden>. Close airports are spread apart: zoom in to see them in place</span></span>
        <div class="map-zoom" hidden>
            <button type="button" data-zoom="in" aria-label="Zoom in">+</button>
            <button type="button" data-zoom="out" aria-label="Zoom out">&minus;</button>
            <button type="button" data-zoom="reset" aria-label="Back to every airport flown"><svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M2 6V2h4M10 2h4v4M14 10v4h-4M6 14H2v-4" fill="none" stroke="currentColor" stroke-width="1.8" /></svg></button>
        </div>
    </figcaption>
</figure>
