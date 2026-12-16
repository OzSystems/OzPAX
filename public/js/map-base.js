// The night palette every map is painted in - the basemap's own land and
// water are recoloured to it (see tintBasemap) so the maps read as one deep
// navy night sky rather than Mapbox's stock grey.
const NIGHT = {
    space: '#02040a',
    land: '#0b1626',
    water: '#050c18',
    border: '#1e3550',
    label: '#6f8aa8',
};

export function createMap(containerId) {
    mapboxgl.accessToken = document.querySelector('meta[name="mapbox-token"]').content;

    const map = new mapboxgl.Map({
        container: containerId,
        style: 'mapbox://styles/mapbox/dark-v11',
        // A globe, so zooming out shows Australia on the curve of the Earth
        // against a starry sky, flattening to a normal map as you zoom in.
        projection: 'globe',
        center: [134.5, -27.5], // Australia
        zoom: window.innerWidth < 720 ? 2.6 : 3.4,
        attributionControl: false,
        fadeDuration: 200,
    });

    map.addControl(new mapboxgl.NavigationControl({ visualizePitch: true }), 'top-right');
    map.addControl(new mapboxgl.AttributionControl({ compact: true }), 'bottom-right');

    map.on('style.load', () => {
        map.setFog({
            color: '#0b1a2e', // the haze at the horizon
            'high-color': '#123a6b', // the atmosphere's glow above it
            'horizon-blend': 0.08,
            'space-color': NIGHT.space,
            'star-intensity': 0.55,
        });
        tintBasemap(map);
    });

    return map;
}

// Recolours what's there of dark-v11's land, water, borders and place labels.
// Every layer is looked up first, so a change to Mapbox's style just leaves
// that layer as it was rather than breaking the map.
function tintBasemap(map) {
    const paint = (layerId, property, value) => {
        if (map.getLayer(layerId)) map.setPaintProperty(layerId, property, value);
    };

    paint('land', 'background-color', NIGHT.land);
    paint('water', 'fill-color', NIGHT.water);

    for (const layer of map.getStyle().layers) {
        if (layer.id.startsWith('admin-0-boundary') && layer.type === 'line') {
            paint(layer.id, 'line-color', NIGHT.border);
        }

        if (layer.type === 'symbol' && /^(country|state|settlement|water|continent)-/.test(layer.id)) {
            paint(layer.id, 'text-color', NIGHT.label);
            paint(layer.id, 'text-halo-color', NIGHT.water);
        }
    }
}

/**
 * A great-circle arc between two [lng, lat] points, as a line of
 * points - flight routes drawn as gentle curves the way aircraft actually
 * fly them, rather than straight lines across a projected map. Longitudes
 * are kept continuous, so a route across the antimeridian isn't drawn the
 * long way round.
 */
export function greatCircleArc([lng1, lat1], [lng2, lat2], steps = 48) {
    const rad = Math.PI / 180;
    const [p1, l1, p2, l2] = [lat1 * rad, lng1 * rad, lat2 * rad, lng2 * rad];
    const d = 2 * Math.asin(Math.sqrt(Math.sin((p2 - p1) / 2) ** 2 + Math.cos(p1) * Math.cos(p2) * Math.sin((l2 - l1) / 2) ** 2));

    if (!(d > 1e-6)) {
        return [[lng1, lat1], [lng2, lat2]];
    }

    const points = [];
    let previous = null;

    for (let i = 0; i <= steps; i++) {
        const f = i / steps;
        const a = Math.sin((1 - f) * d) / Math.sin(d);
        const b = Math.sin(f * d) / Math.sin(d);
        const x = a * Math.cos(p1) * Math.cos(l1) + b * Math.cos(p2) * Math.cos(l2);
        const y = a * Math.cos(p1) * Math.sin(l1) + b * Math.cos(p2) * Math.sin(l2);
        const z = a * Math.sin(p1) + b * Math.sin(p2);
        let lng = Math.atan2(y, x) / rad;
        const lat = Math.atan2(z, Math.hypot(x, y)) / rad;

        if (previous !== null) {
            lng -= Math.round((lng - previous) / 360) * 360;
        }

        previous = lng;
        points.push([lng, lat]);
    }

    return points;
}

/** Every two-point LineString in a collection, redrawn as a great-circle arc. */
export function arcCollection(collection) {
    return {
        ...collection,
        features: collection.features.map((f) => (
            f.geometry?.type === 'LineString' && f.geometry.coordinates.length === 2
                ? { ...f, geometry: { ...f.geometry, coordinates: greatCircleArc(...f.geometry.coordinates) } }
                : f
        )),
    };
}

export function emptyCollection() {
    return { type: 'FeatureCollection', features: [] };
}

// Shared so that route-line colors and their popup legends always match.
export const DEPARTURE_COLOR = '#38bdf8';
export const ARRIVAL_COLOR = '#FF8A5B'; // the brand coral

export function legendDot(color) {
    return `<span class="dot" style="background:${color};color:${color};"></span>`;
}

/** A popup's opening line: the airport or flight in large type, and what it is underneath. */
export function popupTitle(title, sub = '') {
    return `<div class="popup-title">${title}</div>` + (sub ? `<div class="popup-sub">${sub}</div>` : '');
}

// A labelled, divider-topped block within a popup - keeps distinct kinds of
// information (e.g. tier, traffic, passengers) visually separate instead of
// all running together as one flat list of lines. Shared across every map's
// airport popup so they all read the same way.
export function popupSection(heading, bodyHtml) {
    return `<div style="margin-top:10px;padding-top:8px;border-top:1px solid rgba(148,197,255,0.12);">`
        + `<div style="font-size:10.5px;font-weight:700;letter-spacing:0.09em;text-transform:uppercase;color:#8aa1ba;margin-bottom:4px;">${heading}</div>`
        + bodyHtml
        + `</div>`;
}

export function fetchJson(url) {
    return fetch(url).then((res) => res.json());
}

export function refreshSource(map, sourceId, url) {
    fetchJson(url)
        .then((data) => map.getSource(sourceId)?.setData(data))
        .catch((err) => console.error(`${sourceId} refresh failed`, err));
}

// Five clearly distinct hues (not shades of one color) so tiers are easy to
// tell apart at a glance - ordered like a heat scale, hottest/most
// important (Tier 1) to coolest/quietest (Tier 5, the vast majority of
// airports, deliberately muted so the long tail doesn't clutter the map).
// Shared by every map that shows tier-colored airports, so they always agree.
export const TIER_COLOR_HEX = { 1: '#ef4444', 2: '#f97316', 3: '#eab308', 4: '#22c55e', 5: '#64748b' };

export const TIER_COLORS = ['match', ['get', 'tier'],
    1, TIER_COLOR_HEX[1],
    2, TIER_COLOR_HEX[2],
    3, TIER_COLOR_HEX[3],
    4, TIER_COLOR_HEX[4],
    5, TIER_COLOR_HEX[5],
    TIER_COLOR_HEX[5],
];

// Real-world nautical-mile radius per tier.
const TIER_RADIUS_NM = ['match', ['get', 'tier'],
    1, 25,
    2, 15,
    3, 12,
    4, 11,
    5, 8,
    8,
];

// Ground resolution at zoom 20 is ~0.075m/pixel at the equator; dividing by
// cos(latitude) corrects for Web Mercator's north/south stretching. Feeding
// that into a base-2 exponential zoom interpolation from (0, 0) makes the
// circle represent a constant real-world size (the tier's nm radius) at any
// zoom or latitude, rather than a flat pixel radius that never matches the
// map's actual scale as you zoom in or out. Needs each feature to carry its
// latitude as a plain 'lat' property (style expressions can't read it out of
// the geometry) - see attachLatProperty() below.
const NM_IN_METERS = 1852;
const GROUND_RES_AT_Z20 = 0.075;
const TIER_RADIUS_METERS = ['*', NM_IN_METERS, TIER_RADIUS_NM];
const TIER_RADIUS_PX_AT_Z20 = ['/', TIER_RADIUS_METERS, ['*', GROUND_RES_AT_Z20, ['cos', ['*', ['get', 'lat'], Math.PI / 180]]]];
export const TIER_RADIUS_EXPRESSION = ['interpolate', ['exponential', 2], ['zoom'], 0, 0, 20, TIER_RADIUS_PX_AT_Z20];

// TIER_RADIUS_EXPRESSION needs each feature's latitude directly as a
// property - call this on a FeatureCollection before handing it to
// map.getSource(...).setData().
export function attachLatProperty(collection) {
    return {
        ...collection,
        features: collection.features.map((f) => ({
            ...f,
            properties: { ...f.properties, lat: f.geometry.coordinates[1] },
        })),
    };
}

/**
 * Adds VATSpy's worldwide FIR/sector boundary polygons as a light overlay,
 * proxied through our own backend (see MapController::firBoundaries) so the
 * 2MB dataset is fetched from GitHub once and cached rather than on every
 * page load. Purely decorative context - drawn as thin lines only, no fill,
 * so it doesn't compete visually with airports/aircraft on top of it.
 */
export function addFirBoundariesLayer(map) {
    map.addSource('fir-boundaries', { type: 'geojson', data: '/flights/fir-boundaries' });

    map.addLayer({
        id: 'fir-boundaries-lines',
        type: 'line',
        source: 'fir-boundaries',
        paint: {
            'line-color': '#3b6d99',
            'line-width': ['interpolate', ['linear'], ['zoom'], 2, 0.5, 8, 1.2],
            'line-opacity': 0.45,
            'line-dasharray': [3, 2],
        },
    });
}

/**
 * Adds an 'airports' GeoJSON source + a circle layer sized/colored by the
 * feature's 'total' property, with a click popup and hover cursor. Shared by
 * both the live map (in-progress traffic counts) and the past-flights map
 * (historic totals) - only the data feeding the source (and, optionally, the
 * radius scale) differs.
 */
// Screen-space (not geographic) distance, used to disambiguate overlapping
// circles at a click point - see addAirportsLayer's click handler.
function pixelDistanceToPoint(map, point, lngLat) {
    const projected = map.project(lngLat);

    return Math.hypot(projected.x - point.x, projected.y - point.y);
}

function defaultAirportPopupHtml(p) {
    const depNote = p.departuresRerouted ? ` (${p.departuresRerouted} rerouted here)` : '';
    const arrNote = p.arrivalsRerouted ? ` (${p.arrivalsRerouted} rerouted here)` : '';

    return popupTitle(p.icao, p.name)
        + popupSection('Flights', ''
            + `<div class="row"><span>${legendDot(DEPARTURE_COLOR)}Departures${depNote}</span><span class="num">${p.departures}</span></div>`
            + `<div class="row"><span>${legendDot(ARRIVAL_COLOR)}Arrivals${arrNote}</span><span class="num">${p.arrivals}</span></div>`
            + `<div class="row"><strong>Total</strong><strong class="num">${p.total}</strong></div>`);
}

// The glow's radius: the airport's own, scaled up. A zoom-driven radius
// (TIER_RADIUS_EXPRESSION) can't be wrapped in arithmetic - Mapbox only
// allows ['zoom'] as the input of a top-level interpolate - so its stops'
// outputs are scaled instead.
function haloRadius(radius) {
    const grow = (value) => ['+', ['*', value, 1.9], 2];

    if (radius[0] === 'interpolate' && JSON.stringify(radius[2]) === '["zoom"]') {
        return radius.map((part, i) => (i > 2 && i % 2 === 0 ? grow(part) : part));
    }

    return grow(radius);
}

export function addAirportsLayer(map, { onClick, radiusStops, radiusExpression, colorExpression, popupHtml } = {}) {
    map.addSource('airports', { type: 'geojson', data: emptyCollection() });

    const radius = radiusExpression ?? ['interpolate', ['linear'], ['get', 'total'], ...(radiusStops ?? [1, 5, 20, 10, 100, 16, 500, 26])];
    const color = colorExpression ?? ['interpolate', ['linear'], ['get', 'total'], 1, '#38bdf8', 50, '#facc15', 200, '#f97316', 500, '#ef4444'];

    // A soft halo of each airport's own colour underneath it, so the busy
    // ones glow against the night like city lights.
    map.addLayer({
        id: 'airports-glow',
        type: 'circle',
        source: 'airports',
        paint: {
            'circle-radius': haloRadius(radius),
            'circle-color': color,
            'circle-opacity': 0.16,
            'circle-blur': 1,
        },
    });

    map.addLayer({
        id: 'airports-circles',
        type: 'circle',
        source: 'airports',
        paint: {
            'circle-radius': radius,
            'circle-color': color,
            'circle-opacity': 0.8,
            'circle-stroke-width': 1,
            'circle-stroke-color': 'rgba(255, 255, 255, 0.35)',
        },
    });

    map.addLayer({
        id: 'airports-labels',
        type: 'symbol',
        source: 'airports',
        layout: {
            'text-field': ['get', 'icao'],
            'text-font': ['DIN Pro Medium', 'Arial Unicode MS Regular'],
            'text-size': ['interpolate', ['linear'], ['zoom'], 3, 10, 8, 12],
            'text-letter-spacing': 0.05,
            'text-offset': [0, 1.4],
            'text-anchor': 'top',
            'text-allow-overlap': false,
            'text-optional': true,
            // When icons overlap at low zoom, only the busiest airport's
            // label wins the shared space - lower sort key placed first.
            'symbol-sort-key': ['-', 0, ['get', 'total']],
        },
        paint: {
            'text-color': '#d6e4f3',
            'text-halo-color': 'rgba(5, 12, 24, 0.9)',
            'text-halo-width': 1.4,
        },
    });

    const interactiveLayers = ['airports-circles', 'airports-labels'];

    map.on('click', interactiveLayers, (e) => {
        // On the live map an aircraft icon can sit directly over an airport
        // circle (e.g. parked right at the field). When that layer exists,
        // let a hit there take priority - only one popup should ever open
        // for a single click. Harmless no-op on pages with no aircraft layer.
        if (map.getLayer('live-flights-symbols') && map.queryRenderedFeatures(e.point, { layers: ['live-flights-symbols'] }).length > 0) {
            return;
        }

        // Tier 1's circle radius (TIER_RADIUS_EXPRESSION) is real-world-sized
        // and large enough to fully cover nearby lower-tier airports, so a
        // click meant for the small airport underneath still matches both
        // circles - e.features is topmost-paint-order-first, which is
        // whichever was drawn last, not necessarily the one closest to the
        // actual click. Picking by on-screen distance to each candidate's
        // own center instead means a click landing inside a small airport's
        // dot always resolves to that airport, even with a giant Tier 1
        // circle also covering the same pixel.
        const feature = e.features.reduce((closest, candidate) => {
            const distance = pixelDistanceToPoint(map, e.point, candidate.geometry.coordinates);

            return distance < closest.distance ? { feature: candidate, distance } : closest;
        }, { feature: e.features[0], distance: pixelDistanceToPoint(map, e.point, e.features[0].geometry.coordinates) }).feature;

        new mapboxgl.Popup()
            .setLngLat(feature.geometry.coordinates)
            .setHTML((popupHtml ?? defaultAirportPopupHtml)(feature.properties))
            .addTo(map);

        onClick?.(feature);
    });

    map.on('mouseenter', interactiveLayers, () => (map.getCanvas().style.cursor = 'pointer'));
    map.on('mouseleave', interactiveLayers, () => (map.getCanvas().style.cursor = ''));
}
