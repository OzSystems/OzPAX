<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.map-head', ['title' => 'Last 8 Weeks'])
    </head>
    <body>
        @include('partials.flash')
        <div id="map"></div>

        @include('partials.map-nav')

        <div id="stats"></div>

        <script type="module" src="{{ asset('js/recent.js') }}?v={{ filemtime(public_path('js/recent.js')) }}"></script>
    </body>
</html>
