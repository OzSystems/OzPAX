{{-- Everything a map page's <head> shares: Mapbox, the site font and the shared map styles (public/css/maps.css). --}}
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="mapbox-token" content="{{ config('services.mapbox.token') }}">
<title>OzPax &mdash; {{ $title }}</title>
@include('partials.brand-head', ['ogTitle' => 'OzPax - '.$title])
<link rel="preconnect" href="https://fonts.bunny.net">
<link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">
<link href="https://api.mapbox.com/mapbox-gl-js/v3.9.0/mapbox-gl.css" rel="stylesheet">
<script src="https://api.mapbox.com/mapbox-gl-js/v3.9.0/mapbox-gl.js"></script>
<link href="{{ asset('css/maps.css') }}?v={{ filemtime(public_path('css/maps.css')) }}" rel="stylesheet">
{{-- The map views are loaded as modules: version them too, so a deploy never pairs new and cached old scripts --}}
<script type="importmap">{!! json_encode(['imports' => collect(['map-base', 'live', 'past-flights', 'recent', 'heatmap'])->mapWithKeys(fn ($js) => [asset("js/{$js}.js") => asset("js/{$js}.js").'?v='.filemtime(public_path("js/{$js}.js"))])], JSON_UNESCAPED_SLASHES) !!}</script>
