<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.map-head', ['title' => 'Heatmap'])

        <style>
            #stats a.route {
                color: var(--ink);
                text-decoration: none;
            }

            #stats a.route:hover {
                color: #9ec5f4;
            }

            #stats .swatch {
                display: inline-block;
                width: 9px;
                height: 9px;
                border-radius: 3px;
                margin-right: 6px;
                flex: none;
                box-shadow: 0 0 8px currentColor;
            }

            #range-toggle {
                display: flex;
                gap: 2px;
                padding: 3px;
                margin-bottom: 14px;
                border-radius: 999px;
                background: rgba(255, 255, 255, 0.05);
            }

            #range-toggle button {
                flex: 1;
                background: transparent;
                border: none;
                color: var(--muted);
                font: 600 12px var(--sans);
                padding: 7px 8px;
                border-radius: 999px;
                cursor: pointer;
                transition: color 0.15s, background 0.15s;
            }

            #range-toggle button:hover {
                color: var(--ink);
            }

            #range-toggle button.active {
                color: #04223a;
                background: linear-gradient(135deg, #cde2fb, #6da7ec);
            }

            #legend-bar {
                height: 6px;
                border-radius: 3px;
                background: linear-gradient(90deg, #0d366b, #104281 12%, #184f95 24%, #256abf 42%, #3987e5 60%, #6da7ec 76%, #9ec5f4 90%, #cde2fb 100%);
                box-shadow: 0 0 14px rgba(110, 167, 236, 0.35);
            }

            #legend-labels {
                display: flex;
                justify-content: space-between;
                margin: 4px 0 4px;
                font-size: 11px;
                color: var(--faint);
            }
        </style>
    </head>
    <body>
        @include('partials.flash')
        <div id="map"></div>

        @include('partials.map-nav')

        <div id="stats"></div>

        <script type="module" src="{{ asset('js/heatmap.js') }}?v={{ filemtime(public_path('js/heatmap.js')) }}"></script>
    </body>
</html>
