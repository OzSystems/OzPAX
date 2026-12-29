{{-- The airports this pilot flew to in Australian airspace and the routes between them (App\Services\RouteMap) --}}
@php($most = max(1, collect($map['routes'])->max('flights')))
<figure class="route-map">
    <svg viewBox="0 0 {{ \App\Services\RouteMap::WIDTH }} {{ \App\Services\RouteMap::HEIGHT }}" preserveAspectRatio="xMidYMid slice" role="img" aria-label="Map of Australian airspace with {{ count($map['airports']) }} {{ Str::plural('airport', count($map['airports'])) }} on {{ count($map['routes']) }} {{ Str::plural('route', count($map['routes'])) }}">
        <image href="{{ asset('images/australia-airspace.svg') }}?v={{ filemtime(public_path('images/australia-airspace.svg')) }}" width="{{ \App\Services\RouteMap::WIDTH }}" height="{{ \App\Services\RouteMap::HEIGHT }}" />
        @foreach ($map['routes'] as $route)
            <g class="route">
                <title>{{ implode(' – ', $route['ends']) }}: {{ $route['flights'] }} {{ Str::plural('flight', $route['flights']) }}, {{ number_format($route['pax']) }} {{ Str::plural('passenger', $route['pax']) }}</title>
                <path class="route-hit" d="{{ $route['path'] }}" />
                <path class="route-line" d="{{ $route['path'] }}" stroke-width="{{ round(1.4 + 2.4 * $route['flights'] / $most, 1) }}" />
            </g>
        @endforeach
        @foreach ($map['airports'] as $a)
            <circle class="stop" cx="{{ $a['x'] }}" cy="{{ $a['y'] }}" r="{{ $a['r'] }}"><title>{{ $a['icao'] }}{{ $a['name'] ? ' '.$a['name'] : '' }}: {{ $a['visits'] }} {{ Str::plural('visit', $a['visits']) }} on {{ $a['routes'] }} {{ Str::plural('route', $a['routes']) }}</title></circle>
        @endforeach
        @foreach ($map['labels'] as $screen => $labels)
            <g class="labels-{{ $screen }}" aria-hidden="true">
                @foreach ($labels as $l)<text x="{{ $l['x'] }}" y="{{ $l['y'] }}" font-size="{{ $l['size'] }}">{{ $l['icao'] }}</text>@endforeach
            </g>
        @endforeach
    </svg>
    <figcaption>
        <span><b>{{ count($map['airports']) }}</b> {{ Str::plural('airport', count($map['airports'])) }}</span>
        <span><b>{{ count($map['routes']) }}</b> {{ Str::plural('route', count($map['routes'])) }}</span>
        <span class="map-key">Bigger dots and thicker lines are flown more{{ $map['overseas'] ? '. Lines off the edge go beyond the map' : '' }}</span>
    </figcaption>
</figure>
