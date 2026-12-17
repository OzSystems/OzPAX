<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.map-head', ['title' => 'Live Map'])
        @can(\App\Support\Access::EXPLORE_PASSENGERS)
            <meta name="ozpax-explore-passengers" content="1">
        @endcan
        <meta name="ozpax-tier-caps" content="{{ json_encode(config('passengers.tier_caps')) }}">

        <style>
            #travelled-panel {
                position: fixed;
                top: 76px;
                right: 64px;
                z-index: 2;
                width: 240px;
                padding: 12px 16px;
                max-height: calc(100vh - 92px);
                overflow-y: auto;
                animation: panel-in 0.5s 0.1s cubic-bezier(0.2, 0.8, 0.2, 1) both;
            }

            #travelled-panel .panel-header-row {
                display: flex;
                justify-content: space-between;
                align-items: center;
                gap: 8px;
                cursor: pointer;
                user-select: none;
            }

            #travelled-panel .heading {
                margin: 0;
            }

            #travelled-panel .toggle-arrow {
                color: var(--faint);
                font-size: 10px;
                transition: transform 0.2s;
            }

            #travelled-panel.minimized .toggle-arrow {
                transform: rotate(-90deg);
            }

            #travelled-panel .body {
                margin-top: 10px;
            }

            #travelled-panel.minimized .body {
                display: none;
            }

            a.pax-link {
                color: var(--ink);
                text-decoration: none;
            }

            a.pax-link:hover {
                color: var(--coral);
            }

            #passenger-panel {
                position: fixed;
                bottom: 16px;
                right: 16px;
                z-index: 2;
                padding: 14px 16px;
                min-width: 240px;
                max-width: 340px;
                max-height: calc(100vh - 110px);
                overflow-y: auto;
                animation: panel-in 0.3s cubic-bezier(0.2, 0.8, 0.2, 1) both;
            }

            #passenger-panel .panel-header {
                margin-bottom: 6px;
                padding-right: 20px;
            }

            #passenger-panel .panel-header strong {
                color: var(--ink);
                font-size: 15px;
            }

            .panel-muted {
                color: var(--muted);
            }

            #passenger-panel .panel-close {
                float: right;
                color: var(--muted);
                text-decoration: none;
                line-height: 1;
                padding: 2px 4px;
                border-radius: 6px;
            }

            #passenger-panel .panel-close:hover {
                color: var(--ink);
                background: rgba(255, 255, 255, 0.06);
            }

            #passenger-panel .panel-section {
                margin-top: 10px;
                padding-top: 8px;
                border-top: 1px solid var(--rule);
            }

            #passenger-panel .panel-section-heading {
                font-size: 10.5px;
                font-weight: 700;
                letter-spacing: 0.09em;
                text-transform: uppercase;
                color: var(--muted);
                margin-bottom: 4px;
            }

            /* A passenger's journey, as a line of stops */
            .journey {
                list-style: none;
                margin: 4px 0 0;
                padding: 0 0 0 14px;
                border-left: 2px solid rgba(56, 189, 248, 0.35);
            }

            .journey li {
                position: relative;
                padding: 2px 0 6px;
            }

            .journey li::before {
                content: '';
                position: absolute;
                left: -20px;
                top: 8px;
                width: 10px;
                height: 10px;
                border-radius: 50%;
                background: var(--sky);
                box-shadow: 0 0 0 3px rgba(10, 15, 28, 0.9);
            }

            .journey li.ahead::before {
                background: transparent;
                border: 2px dashed var(--faint);
                width: 6px;
                height: 6px;
            }

            .journey li.current::before {
                background: var(--amber);
                box-shadow: 0 0 0 3px rgba(10, 15, 28, 0.9), 0 0 8px rgba(251, 191, 36, 0.7);
            }

            /* Map layers, at the foot of the stats panel */
            #stats-body[hidden] + #layers-section .layers {
                margin-top: 0;
            }

            details.layers {
                margin-top: 14px;
                padding-top: 10px;
                border-top: 1px solid var(--rule);
            }

            details.layers summary {
                cursor: pointer;
                user-select: none;
                list-style: none;
                margin: 0;
            }

            details.layers summary::-webkit-details-marker {
                display: none;
            }

            details.layers summary::after {
                content: ' \25BE';
                color: var(--faint);
            }

            details.layers:not([open]) summary::after {
                content: ' \25B8';
            }

            /* More stats, under the itineraries block: the same dropdown, without the rule above it */
            details.more-stats {
                margin-top: 12px;
                padding-top: 0;
                border-top: 0;
            }

            details.more-stats .summary-block {
                margin-top: 8px;
            }

            .layer-group {
                margin-top: 8px;
            }

            .layer-group-heading {
                color: var(--faint);
                font-size: 11px;
                font-weight: 600;
                margin-bottom: 2px;
            }

            .layer-toggle {
                display: flex;
                align-items: center;
                gap: 7px;
                cursor: pointer;
                color: var(--muted);
                font-size: 12.5px;
                padding: 1px 0;
            }

            .layer-toggle:hover {
                color: var(--ink);
            }

            .layer-toggle input {
                accent-color: var(--coral);
                margin: 0;
            }

            .layer-tiers {
                display: flex;
                flex-wrap: wrap;
                gap: 2px 10px;
                margin: 2px 0 0 20px;
            }

            .layer-tiers .layer-toggle {
                gap: 4px;
            }

            a.layers-reset {
                display: inline-block;
                margin-top: 8px;
                color: var(--coral);
                font-size: 12px;
                text-decoration: none;
            }

            .journey .where {
                color: var(--ink);
                font-weight: 600;
            }

            .status-pill {
                display: inline-block;
                padding: 1px 9px;
                border-radius: 999px;
                font-size: 11.5px;
                font-weight: 700;
                text-transform: capitalize;
                background: rgba(56, 189, 248, 0.15);
                color: #7dd3fc;
            }

            .status-pill.boarded { background: rgba(251, 191, 36, 0.15); color: var(--amber); }
            .status-pill.completed { background: rgba(74, 222, 128, 0.15); color: #4ade80; }

            a.manifest-link,
            a.console-link {
                color: var(--coral);
                text-decoration: none;
                font-size: 12px;
                font-weight: 600;
            }

            a.manifest-link:hover,
            a.console-link:hover {
                color: var(--ink);
            }

            .pax-table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 10px;
                font-size: 12.5px;
            }

            .pax-table th {
                text-align: left;
                cursor: pointer;
                user-select: none;
                color: var(--muted);
                font-weight: 600;
                padding: 6px 8px;
                border-bottom: 1px solid var(--rule);
                position: sticky;
                top: -14px;
                background: rgba(10, 15, 28, 0.96);
            }

            .pax-table th:hover {
                color: var(--ink);
            }

            .pax-table td {
                padding: 5px 8px;
                border-bottom: 1px solid rgba(148, 197, 255, 0.06);
            }

            .pax-table tr:hover td {
                background: rgba(255, 255, 255, 0.03);
            }

            /* Passenger levels in popups: a summary block (see .summary-block), or for each flight on the ground its
               line, a seats bar split by destination, and the key indented beneath */
            .load-block {
                margin-top: 4px;
            }

            .load-block .summary-value {
                font-size: 20px;
            }

            .load-flight + .load-flight {
                margin-top: 10px;
                padding-top: 8px;
                border-top: 1px dashed var(--rule);
            }

            .load-flight .stack {
                margin: 4px 0;
            }

            .load-key {
                padding-left: 10px;
                font-size: 12px;
            }

            .tier-legend {
                display: flex;
                flex-wrap: wrap;
                gap: 4px 12px;
                color: var(--muted);
                font-size: 12px;
            }

            .aircraft-legend {
                display: grid;
                gap: 2px;
                color: var(--muted);
                font-size: 12px;
            }

            @media (max-width: 720px) {
                #travelled-panel {
                    display: none;
                }

                #passenger-panel {
                    left: 10px;
                    right: 10px;
                    bottom: 10px;
                    max-width: none;
                    max-height: 50vh;
                }
            }
        </style>
    </head>
    <body>
        @include('partials.flash')
        <div id="map"></div>

        @include('partials.map-nav')

        <div id="stats"><div id="stats-body"></div><div id="layers-section"></div></div>
        <div id="travelled-panel">
            <div class="panel-header-row" id="travelled-panel-toggle">
                <div class="heading">Most travelled passengers</div>
                <span class="toggle-arrow">&#9660;</span>
            </div>
            <div class="body" id="travelled-panel-body"></div>
        </div>
        <div id="passenger-panel" hidden></div>

        <script type="module" src="{{ asset('js/live.js') }}?v={{ filemtime(public_path('js/live.js')) }}"></script>
    </body>
</html>
