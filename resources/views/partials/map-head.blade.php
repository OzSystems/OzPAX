{{-- Everything a map page's <head> shares: Mapbox, the site font and the shared map styles (public/css/maps.css). --}}
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="mapbox-token" content="{{ config('services.mapbox.token') }}">
<meta name="theme-color" content="#050b16">
<title>{{ config('app.name', 'OzPAX') }} &mdash; {{ $title }}</title>
<link rel="preconnect" href="https://fonts.bunny.net">
<link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">
<link href="https://api.mapbox.com/mapbox-gl-js/v3.9.0/mapbox-gl.css" rel="stylesheet">
<script src="https://api.mapbox.com/mapbox-gl-js/v3.9.0/mapbox-gl.js"></script>
<link href="{{ asset('css/maps.css') }}?v={{ filemtime(public_path('css/maps.css')) }}" rel="stylesheet">
{{-- Every page's script imports ./map-base.js: version it too, so a deploy never pairs a new page script with a cached old base --}}
<script type="importmap">{"imports": {"{{ asset('js/map-base.js') }}": "{{ asset('js/map-base.js') }}?v={{ filemtime(public_path('js/map-base.js')) }}"}}</script>
