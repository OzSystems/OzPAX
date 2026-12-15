<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.map-head', ['title' => 'All History'])
    </head>
    <body>
        @include('partials.flash')
        <div id="map"></div>

        @include('partials.map-nav')

        <div id="stats"></div>

        <script type="module" src="{{ asset('js/past-flights.js') }}?v={{ filemtime(public_path('js/past-flights.js')) }}"></script>
    </body>
</html>
