{{-- Every map (live, history, last 8 weeks, heatmap) on one Mapbox map: public/js/maps.js swaps the view in place. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.map-head', ['title' => $title])
        @can(\App\Support\Access::EXPLORE_PASSENGERS)
            <meta name="ozpax-explore-passengers" content="1">
        @endcan
        <meta name="ozpax-tier-caps" content="{{ json_encode(config('passengers.tier_caps')) }}">
    </head>
    <body data-view="{{ $view }}">
        @include('partials.flash')
        <div id="map"></div>

        @include('partials.map-nav')

        <div id="live-delay" class="glass" role="status" hidden></div>
        <div id="stats"></div>
        <div id="travelled-panel">
            <div class="panel-header-row" id="travelled-panel-toggle">
                <div class="heading">Most travelled passengers</div>
                <span class="toggle-arrow">&#9660;</span>
            </div>
            <div class="body" id="travelled-panel-body"></div>
        </div>
        <div id="passenger-panel" hidden></div>

        <script type="module" src="{{ asset('js/maps.js') }}?v={{ filemtime(public_path('js/maps.js')) }}"></script>
    </body>
</html>
