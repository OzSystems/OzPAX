@extends('console.layout')

@section('title', 'International airports')
@section('crumbs', 'International airports')
@section('heading', 'International airports')
@section('lede', 'The overseas airports passengers can travel to. Any other overseas airport filed on VATSIM is rerouted to the nearest of these; airports in VATPAC never are.')

@push('head')
    <link href="https://api.mapbox.com/mapbox-gl-js/v3.9.0/mapbox-gl.css" rel="stylesheet">
    <script src="https://api.mapbox.com/mapbox-gl-js/v3.9.0/mapbox-gl.js"></script>
    <style>
        #intl-map { height: 480px; border-radius: 12px; overflow: hidden; border: 1px solid var(--rule); background: #060A13; }
        #intl-map .mapboxgl-popup-content { font: 13px/1.45 var(--sans); color: var(--ink); border-radius: 10px; padding: 8px 12px; }
        .key { display: flex; gap: 16px; flex-wrap: wrap; margin-top: 8px; font-size: 13px; color: var(--muted); }
        .key i { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 6px; vertical-align: -1px; }
    </style>
@endpush

@section('content')
    <div class="grid">
        <div class="stat card"><div class="label">International destinations</div><div class="value">{{ number_format($total) }}</div></div>
        <div class="stat card"><div class="label">On the list, not added</div><div class="value">{{ number_format($missing->count()) }}</div></div>
        <div class="stat card"><div class="label">Flights to or from them</div><div class="value">{{ number_format($byRegion->flatten(1)->sum('flights')) }}</div><div class="muted">in the last 8 weeks</div></div>
    </div>

    <h2>Map</h2>
    <div id="intl-map" role="img" aria-label="Map of the {{ $total }} international destinations"></div>
    <div class="key">
        <span><i style="background:#FF8A5B"></i>Flown to Australia nonstop</span>
        <span><i style="background:#94a3b8"></i>One stop away (a long-haul hub)</span>
        <span><i style="background:#7dd3fc"></i>Added by hand</span>
        <span>Bigger icons: more recorded flights in the last 8 weeks</span>
    </div>

    @if ($missing->isNotEmpty())
        <h2>On the list, not added yet</h2>
        <div class="card">
            <p style="margin-top:0">
                Overseas airports with scheduled flights to Australia that aren’t international destinations here yet.
                Adding them reroutes future flights filed near them to them, not somewhere farther off; recalculate
                <a href="{{ route('console.changes') }}">airport changes</a> afterwards for flights already recorded.
            </p>
            <p>
                @foreach ($missing as $m)
                    <span class="pill">{{ $m['icao'] }} · {{ $m['name'] }}</span>
                @endforeach
            </p>
            @can(\App\Support\Access::ADMIN)
            <form method="POST" action="{{ route('console.international.add') }}" onsubmit="return confirm('Add these airports as international destinations?')">
                @csrf
                <button class="btn" type="submit">Add {{ $missing->count() }} airports</button>
            </form>
            @endcan
        </div>
    @endif

    @if ($inVatpac->isNotEmpty())
        <p class="muted">
            On the list but in VATPAC here, so never an international destination:
            @foreach ($inVatpac as $m)
                <span class="pill quiet">{{ $m['icao'] }} · {{ $m['name'] }}</span>
            @endforeach
        </p>
    @endif

    @foreach ($regions as $region => $label)
        @continue(! isset($byRegion[$region]))
        <h2>{{ $label }} <span class="muted" style="font-weight:400;font-size:14px">{{ $byRegion[$region]->count() }}</span></h2>
        <div class="table-scroll">
            <table>
                <thead><tr><th>ICAO</th><th>Airport</th><th>Service to Australia</th><th class="num">Flights, 8 weeks</th><th class="num">Rerouted here</th></tr></thead>
                <tbody>
                    @foreach ($byRegion[$region] as $d)
                        <tr>
                            <td class="mono">{{ $d['icao'] }}</td>
                            <td>{{ $d['name'] }}</td>
                            <td>
                                @if ($d['nonstop'] === null)
                                    <span class="pill quiet">Not on the list</span>
                                @elseif ($d['nonstop'])
                                    <span class="pill good">Nonstop</span>
                                @else
                                    <span class="pill quiet">One stop</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($d['flights']) }}</td>
                            <td class="num">{{ number_format($d['rerouted']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    <script>
        (() => {
            const points = @json($mapPoints);
            const container = document.getElementById('intl-map');
            if (! window.mapboxgl) return;

            mapboxgl.accessToken = @json(config('services.mapbox.token'));
            const map = new mapboxgl.Map({
                container,
                style: 'mapbox://styles/mapbox/dark-v11',
                projection: 'equalEarth',
                center: [150, 5],
                zoom: 1,
                attributionControl: true,
            });
            map.addControl(new mapboxgl.NavigationControl({ showCompass: false }));

            // An airport icon: a round badge in the kind's colour with an aeroplane on it
            const icon = (color) => new Promise((resolve) => {
                const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 48 48">
                    <circle cx="24" cy="24" r="21" fill="${color}" stroke="#060A13" stroke-width="3"/>
                    <path d="M24 9.5c1.2 0 2 1.5 2 3.5v8.6l11 6v3l-11-3.4-.4 7.6 3.6 2.7v2.3L24 38.6l-5.2 1.2v-2.3l3.6-2.7-.4-7.6-11 3.4v-3l11-6V13c0-2 .8-3.5 2-3.5z" fill="#060A13"/>
                </svg>`;
                const img = new Image(48, 48);
                img.onload = () => resolve(img);
                img.src = 'data:image/svg+xml;base64,' + btoa(svg);
            });

            map.on('load', async () => {
                const [nonstop, oneStop, other] = await Promise.all([icon('#FF8A5B'), icon('#94a3b8'), icon('#7dd3fc')]);
                map.addImage('intl-nonstop', nonstop, { pixelRatio: 2 });
                map.addImage('intl-one-stop', oneStop, { pixelRatio: 2 });
                map.addImage('intl-other', other, { pixelRatio: 2 });

                const most = Math.max(1, ...points.map((p) => p.flights));
                map.addSource('intl', {
                    type: 'geojson',
                    data: {
                        type: 'FeatureCollection',
                        features: points.map((p) => ({
                            type: 'Feature',
                            geometry: { type: 'Point', coordinates: [p.lon, p.lat] },
                            properties: { ...p, kind: p.nonstop === null ? 'other' : (p.nonstop ? 'nonstop' : 'one-stop'), share: Math.sqrt(p.flights / most) },
                        })),
                    },
                });

                map.addLayer({
                    id: 'intl-icons',
                    type: 'symbol',
                    source: 'intl',
                    layout: {
                        'icon-image': ['concat', 'intl-', ['get', 'kind']],
                        'icon-size': ['+', 0.75, ['*', 0.6, ['get', 'share']]],
                        'icon-allow-overlap': true,
                        'symbol-sort-key': ['-', 0, ['get', 'flights']],
                        'text-field': ['get', 'icao'],
                        'text-font': ['DIN Pro Medium', 'Arial Unicode MS Regular'],
                        'text-size': 11,
                        'text-offset': [0, 1.5],
                        'text-anchor': 'top',
                        'text-optional': true,
                    },
                    paint: { 'text-color': '#EEF2FB', 'text-halo-color': '#060A13', 'text-halo-width': 1.4 },
                });

                const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                map.on('click', 'intl-icons', (e) => {
                    const p = e.features[0].properties;
                    new mapboxgl.Popup({ offset: 14 })
                        .setLngLat(e.features[0].geometry.coordinates)
                        .setHTML(`<strong>${esc(p.icao)}</strong> ${esc(p.name)}<br>${Number(p.flights).toLocaleString()} flights in 8 weeks · ${Number(p.rerouted).toLocaleString()} rerouted here`)
                        .addTo(map);
                });
                map.on('mouseenter', 'intl-icons', () => { map.getCanvas().style.cursor = 'pointer'; });
                map.on('mouseleave', 'intl-icons', () => { map.getCanvas().style.cursor = ''; });
            });
        })();
    </script>
@endsection
