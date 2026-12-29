import {
    emptyCollection, addAirportsLayer, fetchJson,
    DEPARTURE_COLOR, ARRIVAL_COLOR, legendDot, popupSection, popupTitle, greatCircleArc,
    TIER_COLOR_HEX, TIER_COLORS, TIER_RADIUS_EXPRESSION, attachLatProperty,
} from './map-base.js';

const LIVE_FLIGHTS_URL = '/flights/live/flights';
const LIVE_AIRPORTS_URL = '/flights/live/airports';
const LIVE_PASSENGERS_URL = '/flights/live/passengers';
const LIVE_MOST_TRAVELLED_URL = '/flights/live/most-travelled';
const LIVE_ITINERARY_STATS_URL = '/flights/live/itinerary-stats';
const LIVE_EVENTS_URL = '/flights/live/events';
const passengerDetailUrl = (id) => `/flights/live/passengers/${id}`;
const flightManifestUrl = (sessionId) => `/flights/live/flights/${sessionId}/manifest`;
const MOST_TRAVELLED_EVERY_MS = 60_000; // and only while its panel is open
const POLL_MS = 20_000; // VATSIM datafeed is cached server-side for 15s
const TRAVELLED_PANEL_MINIMIZED_KEY = 'ozpax-travelled-panel-minimized';
const LAYER_SETTINGS_KEY = 'ozpax-live-layers';
const LAYERS_OPEN_KEY = 'ozpax-live-layers-open';

// Between polls aircraft glide on along their heading at their groundspeed,
// never further than the cap below past their last real position. A position
// is already up to a minute or so old when it gets here (VATSIM's own delay,
// then the polls), so the glide starts from when it was sent, not received.
const GLIDE_TICK_MS = 250;
const GLIDE_MAX_SECONDS = 90;
const DELAYED_AFTER_SECONDS = 150; // positions older than this: say so

let map;
let ctx;

let flightsData = emptyCollection(); // airborne only - what's actually drawn as map icons
let groundFlights = []; // on-the-ground sessions, surfaced only via airport popups
let airportsData = emptyCollection();
let itineraryStats = null; // "More stats" (MapController::liveItineraryStats) - fetched only while it's open
let moreStatsOpen = false; // closed on every page load
let moreStatsHours = 24; // 24 hours or 7 days (168)
let liveEvents = []; // VATSIM events and their passengers (MapController::liveEvents)
const eventTripsOpen = new Map(); // event id -> trip list open, once the viewer has toggled it
let selection = null; // { type: 'airport', icao } | { type: 'aircraft', callsign } | { type: 'passenger', detail } | { type: 'options', detail, options }
let polledAt = performance.now(); // when the positions are from, on this browser's clock
let delayedShown = null; // what the delay notice says now
let polledFlights = []; // the last poll's airborne features, the glide's starting points

// Aircraft are blues, kept apart from the airport tier colours: carrying
// passengers, tracked but empty, and untracked.
const TRACKED_LOADED_COLOR = '#7dd3fc';
const TRACKED_EMPTY_COLOR = '#3b82f6';
const UNTRACKED_COLOR = '#64748b';

// The selected passenger's trip: amber, the colour of every "passengers" badge.
const PASSENGER_ROUTE_COLOR = '#fbbf24';

// Set by live.blade.php for holders of "OzPAX Live Map: Explore Passengers": picking passengers from an airport and
// visualising their options. The endpoints check it themselves - this only decides what's offered.
const CAN_EXPLORE = document.querySelector('meta[name="ozpax-explore-passengers"]') !== null;

// How many may wait at an airport of each tier (config('passengers.tier_caps')), set by live.blade.php - an
// airport's gauge fills towards it.
const TIER_CAPS = JSON.parse(document.querySelector('meta[name="ozpax-tier-caps"]')?.content ?? '{}');

// Passenger levels by destination. The first colour is those getting off where
// a flight lands; grey is everyone beyond the top few.
const LOAD_COLORS = ['#7dd3fc', '#fbbf24', '#a78bfa', '#34d399', '#f472b6'];
const LOAD_OTHER_COLOR = '#64748b';
const SEAT_GAUGE_COLOR = '#7dd3fc';
const WAITING_GAUGE_COLOR = '#fbbf24';
const GAUGE_STEPS = 12;

// A passenger's options: the direct route and each connecting stop (see PassengerOptions)
const OPTION_DIRECT_COLOR = '#FF8A5B';

// Names come from an outside source (randomuser.me): never put them into the page as markup.
function esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function fmt(n) {
    return Number(n ?? 0).toLocaleString();
}

// A top-down airliner, drawn at runtime so no binary asset is needed, with a
// soft glow of its own colour so aircraft read as lights against the night.
function loadAircraftIcon(fillColor) {
    const svg = `
        <svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">
            <defs>
                <filter id="g" x="-50%" y="-50%" width="200%" height="200%">
                    <feGaussianBlur stdDeviation="2.4"/>
                </filter>
            </defs>
            <path id="p" d="M32 5c1.9 0 3.2 2.4 3.2 5.6V25l21.8 11.6v4.2l-21.8-6.3-.6 14 6.6 4.8v3.4L32 54.4l-9.2 2.3v-3.4l6.6-4.8-.6-14-21.8 6.3v-4.2L28.8 25V10.6C28.8 7.4 30.1 5 32 5z"
                  fill="${fillColor}" opacity="0.55" filter="url(#g)"/>
            <path d="M32 5c1.9 0 3.2 2.4 3.2 5.6V25l21.8 11.6v4.2l-21.8-6.3-.6 14 6.6 4.8v3.4L32 54.4l-9.2 2.3v-3.4l6.6-4.8-.6-14-21.8 6.3v-4.2L28.8 25V10.6C28.8 7.4 30.1 5 32 5z"
                  fill="${fillColor}" stroke="#04101f" stroke-width="1.4" stroke-linejoin="round"/>
        </svg>`;
    const img = new Image(64, 64);
    return new Promise((resolve) => {
        img.onload = () => resolve(img);
        img.src = `data:image/svg+xml;base64,${btoa(svg)}`;
    });
}

// A ring gauge drawn at runtime: a dark disc, a faint track, and an arc that fills clockwise from the top. One
// image per step (GAUGE_STEPS of them) for each kind, picked per feature by gaugeImage.
function gaugeImageData(fraction, color) {
    const size = 64;
    const canvas = document.createElement('canvas');
    canvas.width = size;
    canvas.height = size;
    const ctx = canvas.getContext('2d');
    const c = size / 2;

    ctx.beginPath();
    ctx.arc(c, c, 29, 0, Math.PI * 2);
    ctx.fillStyle = 'rgba(5, 13, 26, 0.92)';
    ctx.fill();

    ctx.lineWidth = 5;
    ctx.beginPath();
    ctx.arc(c, c, 25, 0, Math.PI * 2);
    ctx.strokeStyle = 'rgba(148, 197, 255, 0.22)';
    ctx.stroke();

    if (fraction > 0) {
        ctx.beginPath();
        ctx.arc(c, c, 25, -Math.PI / 2, -Math.PI / 2 + Math.PI * 2 * fraction);
        ctx.strokeStyle = color;
        ctx.lineCap = 'round';
        ctx.stroke();
    }

    return ctx.getImageData(0, 0, size, size);
}

function addGaugeImages() {
    for (let step = 0; step <= GAUGE_STEPS; step++) {
        map.addImage(`gauge-seats-${step}`, gaugeImageData(step / GAUGE_STEPS, SEAT_GAUGE_COLOR), { pixelRatio: 2 });
        map.addImage(`gauge-waiting-${step}`, gaugeImageData(step / GAUGE_STEPS, WAITING_GAUGE_COLOR), { pixelRatio: 2 });
    }
}

// The gauge image for count out of whole: at least one step, so anyone at all shows on the ring.
function gaugeImage(kind, count, whole) {
    const step = ['max', 1, ['min', GAUGE_STEPS, ['round', ['*', GAUGE_STEPS, ['/', count, ['max', 1, whole]]]]]];

    return ['concat', `gauge-${kind}-`, ['to-string', step]];
}

// A count short enough for a gauge: 1,234 as 1.2k
function shortCount(count) {
    return ['case', ['>=', count, 1000], ['concat', ['to-string', ['/', ['round', ['/', count, 100]], 10]], 'k'], ['to-string', count]];
}

// Copies waiting passengers onto each airport feature. passengers_total is a
// plain number too, as style expressions can't read JSON.
function mergeAirportPassengers(airports, passengers) {
    const byIcao = new Map(passengers.features.map((f) => [f.properties.icao, f.properties.passengers_json]));

    return {
        ...airports,
        features: airports.features.map((f) => {
            const passengersJson = byIcao.get(f.properties.icao) ?? null;
            const data = passengersJson ? JSON.parse(passengersJson) : null;
            const total = data?.total ?? 0;
            // Event passengers don't count towards the tier's limit, so the gauge fills by everyone else
            const events = (data?.byDestination ?? []).reduce((sum, d) => sum + Number(d.event ?? 0), 0);

            return { ...f, properties: { ...f.properties, passengers_json: passengersJson, passengers_total: total, passengers_regular: total - events } };
        }),
    };
}

function airportCoords(icao) {
    return airportsData.features.find((f) => f.properties.icao === icao)?.geometry.coordinates ?? null;
}

// One leg of a selection's links, drawn as a great-circle arc. 'flown' legs
// (behind the aircraft) are solid; 'ahead' legs (still to fly) are dashed.
function line(a, b, kind, part) {
    return { type: 'Feature', geometry: { type: 'LineString', coordinates: greatCircleArc(a, b, 32) }, properties: { kind, part } };
}

/**
 * Lines from the clicked airport to each aircraft flying to or from it, and on
 * to the other airport, coloured by departure or arrival.
 */
function buildAirportLinks(icao) {
    const airportPos = airportCoords(icao);
    if (!airportPos) return { collection: emptyCollection(), callsigns: [] };

    const features = [];
    const callsigns = [];

    for (const flight of flightsData.features) {
        const { dep, arr, callsign } = flight.properties;
        if (dep !== icao && arr !== icao) continue;

        callsigns.push(callsign);
        const aircraftPos = flight.geometry.coordinates;
        const outbound = dep === icao;
        const kind = outbound ? 'departure' : 'arrival';

        features.push(outbound ? line(airportPos, aircraftPos, kind, 'flown') : line(aircraftPos, airportPos, kind, 'ahead'));

        const other = outbound ? arr : dep;
        const otherPos = other && other !== icao ? airportCoords(other) : null;
        if (otherPos) {
            features.push(outbound ? line(aircraftPos, otherPos, kind, 'ahead') : line(otherPos, aircraftPos, kind, 'flown'));
        }
    }

    return { collection: { type: 'FeatureCollection', features }, callsigns };
}

// For the clicked aircraft: where it's come from (solid) and where it's going (dashed).
function buildAircraftLinks(flight) {
    const { dep, arr } = flight.properties;
    const aircraftPos = flight.geometry.coordinates;
    const features = [];

    const depPos = dep ? airportCoords(dep) : null;
    if (depPos) features.push(line(depPos, aircraftPos, 'departure', 'flown'));

    const arrPos = arr ? airportCoords(arr) : null;
    if (arrPos) features.push(line(aircraftPos, arrPos, 'arrival', 'ahead'));

    return { type: 'FeatureCollection', features };
}

const LINK_LAYERS = ['airport-links', 'airport-links-ahead'];

function setLinksVisible(visible) {
    for (const id of LINK_LAYERS) map.setLayoutProperty(id, 'visibility', visible ? 'visible' : 'none');
}

// Only the link lines - called on every glide tick, so they follow the aircraft.
function updateLinks() {
    if (!selection) return;

    if (selection.type === 'airport') {
        map.getSource('airport-links')?.setData(buildAirportLinks(selection.icao).collection);
        return;
    }

    if (selection.type === 'passenger') {
        map.getSource('passenger-route')?.setData(buildPassengerRoute(selection.detail));
        return;
    }

    const flight = flightsData.features.find((f) => f.properties.callsign === selection.callsign);
    if (flight) map.getSource('airport-links')?.setData(buildAircraftLinks(flight));
}

function setAirportEmphasis(opacity, strokeWidth, glowOpacity) {
    map.setPaintProperty('airports-circles', 'circle-opacity', opacity);
    map.setPaintProperty('airports-circles', 'circle-stroke-width', strokeWidth);
    map.setPaintProperty('airports-glow', 'circle-opacity', glowOpacity);
}

function applySelection() {
    if (selection?.type !== 'passenger') {
        map.getSource('passenger-route')?.setData(emptyCollection());
    }

    if (selection?.type !== 'options') {
        map.getSource('passenger-options')?.setData(emptyCollection());
    }

    // Quiet airports on a passenger's routes are marked only while their options are on show
    map.getSource('airports')?.setData(selection?.type === 'options' ? airportsWithOptions(selection.options) : airportsData);

    // Shows or hides everything for an options view (selectionFocus) - and puts it all back after one
    applyLayerSettings();

    if (!selection) {
        map.getSource('airport-links')?.setData(emptyCollection());
        setLinksVisible(false);
        map.setPaintProperty('live-flights-symbols', 'icon-opacity', 1);
        setAirportEmphasis(0.8, 1, 0.16);
        return;
    }

    if (selection.type === 'airport') {
        const { icao } = selection;
        const { collection, callsigns } = buildAirportLinks(icao);
        const isIt = ['==', ['get', 'icao'], icao];

        map.getSource('airport-links')?.setData(collection);
        setLinksVisible(true);
        map.setPaintProperty('live-flights-symbols', 'icon-opacity', [
            'case', ['in', ['get', 'callsign'], ['literal', callsigns]], 1, 0.2,
        ]);
        setAirportEmphasis(['case', isIt, 0.95, 0.25], ['case', isIt, 3, 1], ['case', isIt, 0.35, 0.04]);
        return;
    }

    if (selection.type === 'options') {
        map.getSource('airport-links')?.setData(emptyCollection());
        setLinksVisible(false);
        map.getSource('passenger-options')?.setData(buildOptionLines(selection.options));
        map.setPaintProperty('live-flights-symbols', 'icon-opacity', 1);
        setAirportEmphasis(0.95, 2, 0.3);
        return;
    }

    if (selection.type === 'passenger') {
        const { detail } = selection;
        const onRoute = ['in', ['get', 'icao'], ['literal', passengerRouteIcaos(detail)]];
        const callsign = detail.flight?.callsign ?? null;

        map.getSource('airport-links')?.setData(emptyCollection());
        setLinksVisible(false);
        map.getSource('passenger-route')?.setData(buildPassengerRoute(detail));
        map.setPaintProperty('live-flights-symbols', 'icon-opacity', callsign
            ? ['case', ['==', ['get', 'callsign'], callsign], 1, 0.2]
            : 0.3);
        setAirportEmphasis(['case', onRoute, 0.95, 0.25], ['case', onRoute, 3, 1], ['case', onRoute, 0.35, 0.04]);
        return;
    }

    const flight = flightsData.features.find((f) => f.properties.callsign === selection.callsign);
    if (!flight) {
        selection = null;
        applySelection();
        return;
    }

    const { dep, arr } = flight.properties;
    const inPair = ['in', ['get', 'icao'], ['literal', [dep, arr].filter(Boolean)]];

    map.getSource('airport-links')?.setData(buildAircraftLinks(flight));
    setLinksVisible(true);
    map.setPaintProperty('live-flights-symbols', 'icon-opacity', [
        'case', ['==', ['get', 'callsign'], selection.callsign], 1, 0.2,
    ]);
    setAirportEmphasis(['case', inPair, 0.95, 0.25], ['case', inPair, 3, 1], ['case', inPair, 0.35, 0.04]);
}

function selectAirport(icao) {
    selection = { type: 'airport', icao };
    applySelection();
}

function selectAircraft(callsign) {
    selection = { type: 'aircraft', callsign };
    applySelection();
}

function clearSelection() {
    selection = null;
    applySelection();
}

// --- Gliding aircraft between polls ---

// The point `nm` nautical miles from [lng, lat] along `headingDeg`.
function moveAlong([lng, lat], headingDeg, nm) {
    const rad = Math.PI / 180;
    const d = nm / 3440.065; // angular distance, Earth's radius in nm
    const p1 = lat * rad;
    const h = headingDeg * rad;
    const p2 = Math.asin(Math.sin(p1) * Math.cos(d) + Math.cos(p1) * Math.sin(d) * Math.cos(h));
    const l2 = lng * rad + Math.atan2(Math.sin(h) * Math.sin(d) * Math.cos(p1), Math.cos(d) - Math.sin(p1) * Math.sin(p2));

    return [l2 / rad, p2 / rad];
}

// The live flights, with how many seconds old their positions are. Told from the server's clock (X-Served-At), as the
// viewer's may be wrong.
async function fetchFlights() {
    const res = await fetch(LIVE_FLIGHTS_URL);
    if (!res.ok) throw new Error(`${LIVE_FLIGHTS_URL}: ${res.status}`);
    const flights = await res.json();
    const servedAt = Number(res.headers.get('X-Served-At'));
    const age = flights.positions_at && servedAt ? Math.max(0, servedAt - flights.positions_at) : 0;

    return { flights, from: performance.now() - age * 1000 };
}

// Says so when positions have stopped coming, rather than passing old ones off as live.
function showDelay() {
    const notice = document.getElementById('live-delay');
    if (!notice) return;

    const seconds = (performance.now() - polledAt) / 1000;
    const text = seconds > DELAYED_AFTER_SECONDS ? `Live positions are delayed: these are ${Math.floor(seconds / 60)} min old` : '';
    if (text === delayedShown) return;

    delayedShown = text;
    notice.textContent = text;
    notice.hidden = text === '';
}

function glide() {
    if (polledFlights.length === 0 || document.hidden) return;

    const seconds = Math.min(GLIDE_MAX_SECONDS, (performance.now() - polledAt) / 1000);

    flightsData = {
        ...flightsData,
        features: polledFlights.map((f) => {
            const gs = Number(f.properties.groundspeed ?? 0);
            if (gs < 30) return f;

            return { ...f, geometry: { ...f.geometry, coordinates: moveAlong(f.geometry.coordinates, Number(f.properties.heading ?? 0), gs * seconds / 3600) } };
        }),
    };

    map.getSource('live-flights')?.setData(flightsData);
    updateLinks();
}

// --- Popups ---

// Airports show counts only (thousands can wait); passenger lists are on flights.
function passengersSectionHtml(passengersJson, icao, tier) {
    if (!passengersJson) {
        return popupSection('Passengers waiting', `<span class="panel-muted">Nobody waiting here</span>`);
    }

    const data = JSON.parse(passengersJson);
    const destination = (d) => (CAN_EXPLORE
        ? `<a href="#" class="random-pax" data-icao="${esc(icao)}" data-destination="${esc(d.icao)}" title="Open a random passenger going here">${esc(d.icao)}</a>`
        : esc(d.icao)) + (d.tier ? ` <span class="panel-muted">T${d.tier}</span>` : '');
    const parts = topParts(
        (data.byDestination ?? []).sort((a, b) => b.count - a.count)
            .map((d) => ({
                label: `Going to ${destination(d)}` + (d.event ? ` <span class="event-tag">${fmt(d.event)} event</span>` : ''),
                text: `Going to ${d.icao}` + (d.event ? ` (${d.event} event)` : ''),
                value: d.count,
            })),
        LOAD_COLORS,
        (count) => `${count} more destinations`,
    );
    const cap = Number(TIER_CAPS[tier] ?? 0);
    const events = (data.byDestination ?? []).reduce((sum, d) => sum + Number(d.event ?? 0), 0);
    const regular = data.total - events;
    // Event passengers sit outside the tier's limit
    const sub = [
        cap ? `${percent(regular, cap)}% of the ${fmt(cap)} a Tier ${tier} airport can hold` : '',
        events ? `${fmt(events)} for events, not counted towards that` : '',
    ].filter(Boolean).join(' · ');

    const pick = CAN_EXPLORE
        ? `<div class="row"><a href="#" class="random-pax" data-icao="${esc(icao)}">Open a random passenger &#9656;</a></div>`
        : '';

    return popupSection('Passengers waiting', loadBlockHtml({ value: data.total, label: 'waiting', sub, parts, whole: data.total, more: pick }));
}

// "View list" link that opens a flight's manifest in #passenger-panel.
function manifestLinkHtml(callsign) {
    return `<a href="#" class="manifest-link" data-callsign="${esc(callsign)}">View passenger list &#9656;</a>`;
}

function percent(part, whole) {
    return whole ? Math.round((part / whole) * 100) : 0;
}

// The first few of some counts (already in order), each in its own colour, and the rest as one grey part.
function topParts(entries, colors, othersLabel) {
    const parts = entries.slice(0, colors.length).map((e, i) => ({ ...e, color: colors[i] }));
    const rest = entries.slice(colors.length);

    if (rest.length > 0) {
        const label = othersLabel(rest.length);
        parts.push({ label, text: label, value: rest.reduce((sum, e) => sum + e.value, 0), color: LOAD_OTHER_COLOR });
    }

    return parts;
}

// Who's on a flight: those getting off where it lands first, then each place they're connecting on to.
function manifestParts(p) {
    // On board by where they're going (MapController::buildLiveFlights); names come with the passenger list
    const byDestination = new Map(Object.entries(JSON.parse(p.manifest_by_destination_json ?? '{}')).map(([icao, n]) => [icao, Number(n)]));

    const off = byDestination.get(p.arr) ?? 0;
    byDestination.delete(p.arr);

    const onward = topParts(
        [...byDestination.entries()].sort((a, b) => b[1] - a[1])
            .map(([icao, count]) => ({ label: `Connecting on to ${esc(icao)}`, text: `Connecting on to ${icao}`, value: count })),
        LOAD_COLORS.slice(1),
        (count) => `Connecting on to ${count} other airports`,
    );

    return [
        ...(off > 0 ? [{ label: `Getting off at ${esc(p.arr)}`, text: `Getting off at ${p.arr}`, value: off, color: LOAD_COLORS[0] }] : []),
        ...onward,
    ];
}

// A stacked bar of the parts, each as a share of the whole - for a flight the whole is its seats, so what's
// left of the bar is the empty seats.
function loadStackHtml(parts, whole) {
    const share = (value) => (whole ? Math.min(100, (value / whole) * 100) : 0);

    return `<div class="stack" role="img" aria-label="${esc(parts.map((p) => `${p.text} ${fmt(p.value)}`).join(', '))}">`
        + parts.filter((p) => p.value > 0).map((p) => `<span style="width:${share(p.value)}%;background:${p.color}"></span>`).join('')
        + `</div>`;
}

function loadRowsHtml(parts) {
    return parts.map((p) => `<div class="row"><span>${legendDot(p.color)}${p.label}</span><span class="num">${fmt(p.value)}</span></div>`).join('');
}

// The summary-block look of the live map's side panel: a big number, what it means, then the bar and its key.
function loadBlockHtml({ value, label, sub, parts, whole, more = '' }) {
    return `<div class="summary-block load-block">`
        + `<span class="summary-value">${fmt(value)}</span><span class="summary-label">${label}</span>`
        + (sub ? `<div class="summary-sub">${sub}</div>` : '')
        + loadStackHtml(parts, whole)
        + loadRowsHtml(parts)
        + more
        + `</div>`;
}

// One flight on the ground. Its seats stay empty until it pushes back, and full until it has parked after landing.
function groundFlightHtml(p) {
    const count = Number(p.manifest_count ?? 0);
    const capacity = Number(p.capacity ?? 0);
    const parts = manifestParts(p);
    const header = `<div class="row"><span><strong>${esc(p.callsign)}</strong> <span class="panel-muted">${esc(p.aircraft ?? '?')}</span> ${p.landed_icao ? `from ${esc(p.dep ?? '?')}, taxiing in` : `→ ${esc(p.arr ?? '?')}`}</span>`
        + `<span class="num">${fmt(count)}/${capacity ? fmt(capacity) : '?'}${count && capacity ? ` <span class="panel-muted">· ${percent(count, capacity)}%</span>` : ''}</span></div>`;

    if (count === 0) {
        return `<div class="load-flight">${header}${loadStackHtml([], capacity)}<div class="summary-sub">${p.landed_icao ? 'No passengers on board' : 'Passengers get on when it pushes back'}</div></div>`;
    }

    return `<div class="load-flight">${header}${loadStackHtml(parts, Math.max(capacity, count))}`
        + `<div class="load-key">${loadRowsHtml(parts)}<div class="row">${manifestLinkHtml(p.callsign)}</div></div></div>`;
}

// Aircraft on the ground aren't drawn on the map; they're listed here.
function groundAircraftSectionHtml(icao) {
    const here = groundFlights.filter((f) => (f.properties.landed_icao ?? f.properties.dep) === icao);

    if (here.length === 0) {
        return popupSection('On the ground', `<span class="panel-muted">No aircraft boarding or taxiing in</span>`);
    }

    return popupSection(`On the ground · ${here.length}`, here.map((f) => groundFlightHtml(f.properties)).join(''));
}

function airportPopupHtml(p) {
    const depNote = p.departuresRerouted ? ` <span class="panel-muted">(${p.departuresRerouted} rerouted)</span>` : '';
    const arrNote = p.arrivalsRerouted ? ` <span class="panel-muted">(${p.arrivalsRerouted} rerouted)</span>` : '';
    const tierColor = TIER_COLOR_HEX[p.tier] ?? TIER_COLOR_HEX[5];

    return popupTitle(esc(p.icao), `${esc(p.name)} · ${legendDot(tierColor)}Tier ${p.tier} · ${fmt(p.movements_8w)} movements in 8 weeks`)
        + popupSection('In the air now', ''
            + `<div class="row"><span>${legendDot(DEPARTURE_COLOR)}Departed${depNote}</span><span class="num">${p.departures}</span></div>`
            + `<div class="row"><span>${legendDot(ARRIVAL_COLOR)}Inbound${arrNote}</span><span class="num">${p.arrivals}</span></div>`)
        + groundAircraftSectionHtml(p.icao)
        + passengersSectionHtml(p.passengers_json, p.icao, p.tier);
}

function aircraftPopupHtml(p) {
    const altitude = Number(p.altitude ?? 0);
    const level = altitude >= 10000 ? `FL${Math.round(altitude / 100)}` : `${fmt(altitude)} ft`;
    const flightLine = `<div class="row" style="margin-top:6px;"><span>${legendDot(DEPARTURE_COLOR)}<strong>${esc(p.dep ?? '????')}</strong></span><span class="panel-muted">✈</span><span>${legendDot(ARRIVAL_COLOR)}<strong>${esc(p.arr ?? '????')}</strong></span></div>`;
    const speeds = `<div class="row panel-muted"><span>${level}</span><span>${fmt(p.groundspeed)} kt</span><span>${Math.round(Number(p.heading ?? 0))}°</span></div>`;

    if (!p.connected_on_ground) {
        return popupTitle(esc(p.callsign), esc(p.aircraft ?? ''))
            + flightLine + speeds
            + popupSection('Passengers', `<span class="panel-muted">Connected in the air, so not tracked by OzPax</span>`);
    }

    const count = Number(p.manifest_count ?? 0);
    const capacity = Number(p.capacity ?? 0);
    const passengers = count
        ? loadBlockHtml({
            value: count,
            label: 'on board',
            sub: `of ${fmt(capacity)} seats · ${percent(count, capacity)}% full`,
            parts: manifestParts(p),
            whole: Math.max(capacity, count),
            more: `<div class="row">${manifestLinkHtml(p.callsign)}</div>`,
        })
        : `<span class="panel-muted">No passengers on board</span>`;

    return popupTitle(esc(p.callsign), esc(p.aircraft ?? ''))
        + flightLine + speeds
        + popupSection('Passengers', passengers);
}

// --- #passenger-panel ---

// Every panel view starts with the same close control, wired up the same
// way - centralised so the color/behavior only needs fixing in one place.
function closeButtonHtml() {
    return `<a href="#" id="passenger-panel-close" class="panel-close" aria-label="Close">✕</a>`;
}

function bindPanelClose(panel, onClose) {
    document.getElementById('passenger-panel-close')?.addEventListener('click', (e) => {
        e.preventDefault();
        panel.hidden = true;
        onClose?.();
    });
}

function panelSection(heading, bodyHtml) {
    return `<div class="panel-section">`
        + `<div class="panel-section-heading">${heading}</div>`
        + bodyHtml
        + `</div>`;
}

let manifestTableState = null; // { callsign, manifest, sortKey, sortDir }

function manifestTableHtml({ callsign, manifest, sortKey, sortDir }) {
    const sorted = [...manifest].sort((a, b) => {
        const cmp = String(a[sortKey] ?? '').localeCompare(String(b[sortKey] ?? ''));
        return sortDir === 'asc' ? cmp : -cmp;
    });

    const arrow = (key) => (sortKey === key ? (sortDir === 'asc' ? ' ▲' : ' ▼') : '');
    const rows = sorted
        .map((m) => `<tr><td><a href="#" class="pax-link" data-id="${Number(m.id)}">${esc(m.name)}</a></td><td>${esc(m.destination)}</td></tr>`)
        .join('');

    return closeButtonHtml()
        + `<div class="panel-header"><strong>${esc(callsign)}</strong><br><span class="panel-muted">${manifest.length} passengers on board</span></div>`
        + `<table class="pax-table"><thead><tr>`
        + `<th data-sort="name">Name${arrow('name')}</th>`
        + `<th data-sort="destination">Going to${arrow('destination')}</th>`
        + `</tr></thead><tbody>${rows}</tbody></table>`;
}

function renderManifestTable() {
    const panel = document.getElementById('passenger-panel');
    if (!panel || !manifestTableState) return;

    if (selection?.type === 'passenger') clearSelection();

    panel.innerHTML = manifestTableHtml(manifestTableState);
    panel.hidden = false;
    minimizeTravelledPanel();
    bindPanelClose(panel, () => (manifestTableState = null));
}

async function showManifestTable(callsign, sessionId) {
    let manifest;
    try {
        manifest = await fetchJson(flightManifestUrl(sessionId));
    } catch {
        return;
    }
    if (!Array.isArray(manifest)) return;

    manifestTableState = { callsign, manifest, sortKey: 'destination', sortDir: 'asc' };
    renderManifestTable();
}

document.addEventListener('click', (e) => {
    const link = e.target.closest('.manifest-link');
    if (!link) return;
    e.preventDefault();

    const callsign = link.dataset.callsign;
    const feature = [...flightsData.features, ...groundFlights].find((f) => f.properties.callsign === callsign);
    if (feature) showManifestTable(callsign, feature.properties.session_id);
});

document.addEventListener('click', (e) => {
    const th = e.target.closest('th[data-sort]');
    if (!th || !manifestTableState) return;

    const key = th.dataset.sort;
    if (manifestTableState.sortKey === key) {
        manifestTableState.sortDir = manifestTableState.sortDir === 'asc' ? 'desc' : 'asc';
    } else {
        manifestTableState.sortKey = key;
        manifestTableState.sortDir = 'asc';
    }

    renderManifestTable();
});

// --- A passenger's options (developers) ---

/**
 * The live airports plus any on a passenger's routes that the live map doesn't have.
 */
function airportsWithOptions(options) {
    const known = new Set(airportsData.features.map((f) => f.properties.icao));
    const extra = optionAirports(options)
        .filter((icao) => !known.has(icao) && options.coords?.[icao])
        .map((icao) => ({
            type: 'Feature',
            geometry: { type: 'Point', coordinates: options.coords[icao] },
            properties: {
                icao,
                name: options.airports?.[icao]?.name ?? icao,
                tier: options.airports?.[icao]?.tier ?? null,
                departures: 0,
                arrivals: 0,
                total: 0,
                passengers_json: null,
                passengers_total: 0,
                passengers_regular: 0,
            },
        }));

    return extra.length ? attachLatProperty({ ...airportsData, features: [...airportsData.features, ...extra] }) : airportsData;
}

function selectionFocus() {
    if (selection?.type !== 'options') return null;

    const { options } = selection;

    return {
        icaos: optionAirports(options),
        callsigns: options.airborne,
    };
}

// Every airport on any of a passenger's routes: where they are, their destination, and each first and second stop
function optionAirports(options) {
    const stops = options.vias.flatMap((v) => [v.icao, ...(v.then ?? []).map((t) => t.icao)]);
    return [...new Set([options.current, options.destination, ...stops])];
}

// label: what the leg's midpoint says on the map - how often it's been flown
function optionLine(a, b, part, score, label, extra = {}) {
    return { type: 'Feature', geometry: { type: 'LineString', coordinates: greatCircleArc(a, b, 32) }, properties: { part, score, label, ...extra } };
}

// 1st, 2nd, 3rd... - the order boarding would pick a passenger's stops in
function ordinal(n) {
    const tens = n % 100;
    const suffix = tens >= 11 && tens <= 13 ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' }[n % 10] ?? 'th');
    return `${n}${suffix}`;
}

// One colour per route on the options map, in the panel's order
const ROUTE_COLORS = ['#5BC0FF', '#B08CFF', '#4FD1A5', '#FFD166', '#FF7EB6', '#7FE3F0', '#C3E88D', '#F4A261', '#A0A8FF', '#FF9F80'];
const ROUTE_GAP_PX = 4;

/**
 * Every route to the destination through a stop, as boarding would take them: each first stop in turn, straight on
 * from it, then via each second stop. chance is of that route alone, from where the passenger is now; weak marks a
 * last leg flown too rarely to count as a connection by itself (it still adds to the stop's chance).
 */
function optionRoutes(o) {
    const routes = [];

    for (const via of o.vias) {
        if (via.direct_on) {
            routes.push({ via: via.icao, stops: [o.current, via.icao, o.destination], legs: [via.first_leg, via.direct_on.flights], chance: via.direct_on.chance, weak: !via.direct_onward });
        }
        for (const then of via.then ?? []) {
            routes.push({ via: via.icao, stops: [o.current, via.icao, then.icao, o.destination], legs: [via.first_leg, then.leg, then.last_leg], chance: then.chance, weak: false });
        }
    }

    routes.forEach((route, i) => { route.color = ROUTE_COLORS[i % ROUTE_COLORS.length]; });

    return routes;
}

function legLabel(flights) {
    return `${fmt(flights)} ${flights === 1 ? 'flight' : 'flights'}`;
}

function buildOptionLines(options) {
    const at = (icao) => options.coords?.[icao] ?? airportCoords(icao);
    const here = at(options.current);
    const there = at(options.destination);
    const features = [];

    // The direct route only if it has ever been flown - a passenger can still wait for one that never comes
    if (here && there && options.direct.flights > 0) {
        features.push(optionLine(here, there, 'direct', options.direct.chance, `${legLabel(options.direct.flights)} direct`));
    }

    // Each route in its own colour. Routes sharing a leg (say the first flight to a stop with several ways on) run
    // side by side there, so the split shows; the leg's flights are labelled once.
    const routes = optionRoutes(options);
    const byLeg = new Map();

    routes.forEach((route) => {
        for (let i = 0; i < route.stops.length - 1; i++) {
            const key = `${route.stops[i]}>${route.stops[i + 1]}`;
            if (!byLeg.has(key)) byLeg.set(key, { from: route.stops[i], to: route.stops[i + 1], flights: route.legs[i], uses: [] });
            byLeg.get(key).uses.push({ route, last: i === route.stops.length - 2 });
        }
    });

    for (const leg of byLeg.values()) {
        const a = at(leg.from);
        const b = at(leg.to);
        if (!a || !b) continue;

        leg.uses.forEach(({ route, last }, i) => {
            const offset = (i - (leg.uses.length - 1) / 2) * ROUTE_GAP_PX;
            features.push(optionLine(a, b, 'route', route.chance, i === 0 ? legLabel(leg.flights) : '', {
                color: route.color,
                offset,
                weak: last && route.weak,
            }));
        });
    }

    // Each stop's place in boarding's order of choice, above the airport
    for (const via of options.vias) {
        const stop = at(via.icao);
        if (!stop) continue;
        features.push({ type: 'Feature', geometry: { type: 'Point', coordinates: stop }, properties: { part: 'choice', label: `${ordinal(via.choice)} choice` } });
    }

    return { type: 'FeatureCollection', features };
}

const RULED_OUT_TEXT = {
    international: 'international',
    below_hop_tier: 'too quiet to connect at',
    weak_leg: 'leg flown too rarely',
    farther: 'farther from the destination',
    no_onward_route: 'no way on from there',
    direct_likelier: 'waiting for a direct flight is likelier',
};

function optionsPanelHtml(detail, o) {
    const nowFlights = (callsigns) => (callsigns.length ? ` · <strong>on the ground now: ${callsigns.map(esc).join(', ')}</strong>` : '');
    const pct = (chance) => `${Math.round(chance)}%`;
    const direct = `<div class="row"><span>${legendDot(OPTION_DIRECT_COLOR)}<strong>Direct to ${esc(o.destination)}</strong></span><span class="num">${o.direct.flights > 0 ? pct(o.direct.chance) : '–'}</span></div>`
        + `<div class="row indent panel-muted"><span>${o.direct.flights > 0 ? `flown ${esc(o.current)} → ${esc(o.destination)} in 8 weeks` : `nobody flew ${esc(o.current)} → ${esc(o.destination)} in 8 weeks`}`
        + `${o.direct.flights > 0 ? ` (${fmt(o.direct.flights)})` : ''}${o.direct.other_way > 0 ? ` (${fmt(o.direct.other_way)} the other way, not counted)` : ''}${nowFlights(o.direct.on_ground)}</span></div>`;

    let connections;

    if (o.connections_blocked) {
        connections = `<span class="panel-muted">${esc(o.connections_blocked)}</span>`;
    } else if (o.vias.length === 0) {
        connections = `<span class="panel-muted">No stop on the network gets them closer with a way on to ${esc(o.destination)}.</span>`;
    } else {
        // Each stop with its chance counting every way on, then each of its routes in its map colour
        const tier = (t) => (t ? ` <span class="panel-muted">T${t}</span>` : '');
        const routes = optionRoutes(o);

        connections = o.vias.map((v) => {
            const lines = routes.filter((r) => r.via === v.icao).map((r) => {
                const path = r.stops.slice(1).map(esc).join(' → ');
                const legs = r.legs.map(fmt).join(' · ');
                return `<div class="row indent"><span>${legendDot(r.color)}${path}${r.weak ? ' <span class="panel-muted">(last leg rarely flown)</span>' : ''}</span><span class="num">${pct(r.chance)}</span></div>`
                    + `<div class="row indent2"><span>${legs} flights</span></div>`;
            }).join('');

            const why = v.direct_onward ? `direct on ${pct(v.direct_on_chance)}` : 'every way on';
            return `<div class="row"><span><span class="choice-tag">${ordinal(v.choice)}</span> via <strong>${esc(v.icao)}</strong>${tier(v.tier)} <span class="panel-muted">· ${v.direct_onward ? '1 more flight' : '2 more flights'}, ranked by ${why}</span></span><span class="num"><strong>${pct(v.chance)}</strong></span></div>`
                + lines
                + (v.on_ground.length ? `<div class="row indent panel-muted"><span>${nowFlights(v.on_ground).replace(' · ', '')}</span></div>` : '');
        }).join('')
            + `<div class="row panel-muted" style="margin-top:4px"><span>Flights flown each leg their way in 8 weeks; % is the chance of getting there before they give up. A stop's bold % counts every way on from it, its routes' are each on their own. 1st, 2nd... is the order boarding picks stops in if flights to all of them were on the ground at once: a stop with a direct route on (${fmt(o.min_connection_flights)}+ flights) first, the likeliest direct flight on winning; then the rest, by every way on.</span></div>`;
    }

    const ruledOut = Object.entries(o.ruled_out ?? {});
    const ruledOutHtml = ruledOut.length
        ? `<div class="row panel-muted" style="margin-top:6px"><span>Not stops: ${ruledOut.map(([why, n]) => `${n} ${esc(RULED_OUT_TEXT[why] ?? why)}`).join(', ')}</span></div>`
        : '';

    return closeButtonHtml()
        + `<div class="panel-header"><strong>${esc(detail.name)}</strong><br><span class="panel-muted">Options from ${esc(o.current)} to ${esc(o.destination)} · ${o.legs} of ${o.max_hops} flights taken</span></div>`
        + panelSection('Direct', direct)
        + panelSection(`Connections · ${o.vias.length}`, connections + ruledOutHtml)
        + panelSection('Map', `<span class="panel-muted">Showing only these airports, and aircraft flying these legs now.</span><br><a href="#" class="options-back" data-id="${Number(detail.id)}">Back to the passenger &#9666;</a>`);
}

function showPassengerOptions(id) {
    const panel = document.getElementById('passenger-panel');
    const detail = selection?.type === 'passenger' ? selection.detail : null;
    if (!panel || !detail?.options_url) return;

    fetchJson(detail.options_url).then((options) => {
        panel.innerHTML = optionsPanelHtml(detail, options);
        panel.hidden = false;
        bindPanelClose(panel, () => clearSelection());

        selection = { type: 'options', detail, options };
        applySelection();

        const points = optionAirports(options)
            .map((icao) => options.coords?.[icao] ?? airportCoords(icao))
            .filter(Boolean);
        if (points.length > 1) {
            const bounds = points.reduce((b, p) => b.extend(p), new mapboxgl.LngLatBounds(points[0], points[0]));
            map.fitBounds(bounds, { padding: { top: 110, bottom: 60, left: 300, right: 380 }, maxZoom: 6.5, duration: 1200 });
        }
    });
}

document.addEventListener('click', (e) => {
    const link = e.target.closest('.options-link');
    if (!link) return;
    e.preventDefault();
    showPassengerOptions(link.dataset.id);
});

document.addEventListener('click', (e) => {
    const link = e.target.closest('.options-back');
    if (!link) return;
    e.preventDefault();
    selectPassenger(link.dataset.id);
});

// From an airport's popup: open a random passenger waiting there (for one destination, or any)
document.addEventListener('click', (e) => {
    const link = e.target.closest('.random-pax');
    if (!link) return;
    e.preventDefault();

    const params = link.dataset.destination ? `?destination=${encodeURIComponent(link.dataset.destination)}` : '';
    fetchJson(`/flights/live/airports/${encodeURIComponent(link.dataset.icao)}/random-passenger${params}`)
        .then((found) => {
            if (found?.id) selectPassenger(found.id);
        })
        .catch(() => {});
});
const ENDED_STATUSES = ['completed', 'stranded', 'cancelled'];

function passengerCoords(detail, icao) {
    return (icao && (detail.coords?.[icao] ?? airportCoords(icao))) || null;
}

// Where the passenger's flight is right now: its gliding map position while
// airborne, else the position the detail was fetched with.
function passengerFlightPosition(detail) {
    const flight = detail.flight;
    if (!flight) return null;

    const live = flightsData.features.find((f) => f.properties.callsign === flight.callsign);

    return live?.geometry.coordinates ?? (flight.airborne ? flight.position : null);
}

/**
 * A passenger's trip: flights flown solid, the current one dashed ahead of the
 * aircraft, and a dotted line on to the destination.
 */
function buildPassengerRoute(detail) {
    const features = [];
    const add = (a, b, part) => {
        if (a && b && (a[0] !== b[0] || a[1] !== b[1])) features.push(line(a, b, 'passenger', part));
    };

    for (const leg of detail.history) {
        add(passengerCoords(detail, leg.dep), passengerCoords(detail, leg.arr), 'flown');
    }

    let from = detail.current_icao;

    if (detail.flight) {
        const depPos = passengerCoords(detail, detail.flight.dep);
        const arrPos = passengerCoords(detail, detail.flight.arr);
        const position = passengerFlightPosition(detail);

        if (position) {
            add(depPos, position, 'flown');
            add(position, arrPos, 'ahead');
        } else {
            add(depPos, arrPos, 'ahead');
        }

        from = detail.flight.arr;
    }

    if (!ENDED_STATUSES.includes(detail.status) && from !== detail.destination) {
        add(passengerCoords(detail, from), passengerCoords(detail, detail.destination), 'onward');
    }

    return { type: 'FeatureCollection', features };
}

function passengerRouteIcaos(detail) {
    return [detail.origin, detail.destination, detail.current_icao, detail.flight?.arr, ...detail.history.map((leg) => leg.arr)].filter(Boolean);
}

function fitPassengerRoute(detail) {
    const points = passengerRouteIcaos(detail).map((icao) => passengerCoords(detail, icao)).filter(Boolean);
    const position = passengerFlightPosition(detail);
    if (position) points.push(position);
    if (points.length === 0) return;

    const bounds = points.reduce((b, p) => b.extend(p), new mapboxgl.LngLatBounds(points[0], points[0]));
    map.fitBounds(bounds, { padding: { top: 110, bottom: 60, left: 300, right: 380 }, maxZoom: 6.5, duration: 1200 });
}

// A passenger's trip as a line of stops, through to the destination ahead.
function passengerDetailHtml(d) {
    const stops = [`<li><span class="where">${esc(d.origin)}</span> <span class="panel-muted">started here</span></li>`];

    for (const leg of d.history) {
        stops.push(`<li><span class="where">${esc(leg.arr)}</span> <span class="panel-muted">on ${esc(leg.callsign)}${leg.aircraft_icao ? ` · ${esc(leg.aircraft_icao)}` : ''}</span></li>`);
    }

    if (d.flight) {
        const state = d.flight.airborne ? 'flying now' : d.flight.landed_icao ? 'landed, taxiing in' : 'boarded, on the ground';
        stops.push(`<li class="current"><span class="where">${esc(d.flight.arr)}</span> <span class="panel-muted">on ${esc(d.flight.callsign)}${d.flight.aircraft_icao ? ` · ${esc(d.flight.aircraft_icao)}` : ''} · ${state}</span></li>`);
    }

    if (!ENDED_STATUSES.includes(d.status) && d.flight?.arr !== d.destination) {
        stops.push(`<li class="ahead"><span class="where">${esc(d.destination)}</span> <span class="panel-muted">still to go</span></li>`);
    }

    const status = d.status === 'waiting'
        ? `Waiting at ${esc(d.current_icao)}`
        : d.status === 'boarded' ? (d.flight?.airborne ? 'In the air' : d.flight?.landed_icao ? `Taxiing in at ${esc(d.flight.landed_icao)}` : `Boarded at ${esc(d.current_icao)}`) : esc(d.status);
    const flown = d.history.length;
    const consoleSection = d.console_url
        ? panelSection('Console', `<a class="console-link" href="${esc(d.console_url)}">Why they boarded what they did &#9656;</a>`)
        : '';

    const optionsSection = d.options_url
        ? panelSection('Developer', `<a href="#" class="options-link" data-id="${Number(d.id)}">Visualise all options &#9656;</a>`)
        : '';

    return closeButtonHtml()
        + `<div class="panel-header"><strong>${esc(d.name)}</strong><br><span class="panel-muted">${esc(d.origin)} → ${esc(d.destination)}</span></div>`
        + `<span class="status-pill ${esc(d.status)}">${status}</span>`
        + panelSection(`Journey · ${flown} ${flown === 1 ? 'flight' : 'flights'} flown`, `<ul class="journey">${stops.join('')}</ul>`)
        + consoleSection
        + optionsSection;
}

function selectPassenger(id) {
    const panel = document.getElementById('passenger-panel');
    if (!panel) return Promise.resolve();

    return fetchJson(passengerDetailUrl(id)).then((detail) => {
        manifestTableState = null;
        panel.innerHTML = passengerDetailHtml(detail);
        panel.hidden = false;
        minimizeTravelledPanel();
        bindPanelClose(panel, () => {
            if (selection?.type === 'passenger') clearSelection();
        });

        selection = { type: 'passenger', detail };
        applySelection();
        fitPassengerRoute(detail);
    });
}

document.addEventListener('click', (e) => {
    const link = e.target.closest('.pax-link');
    if (!link) return;
    e.preventDefault();
    selectPassenger(link.dataset.id);
});

// --- Side panels ---

// The top of the stats panel: flights being tracked, then every passenger
// itinerary under way, broken down by where those passengers are.
function summaryHtml({ airborne, onGround, waiting, boardedOnGround, flying }) {
    const itineraries = waiting + boardedOnGround + flying;
    const parts = [
        { label: 'Waiting for a flight', value: waiting, color: '#64748b' },
        { label: 'On board, on the ground', value: boardedOnGround, color: '#fbbf24' },
        { label: 'In the air', value: flying, color: '#7dd3fc' },
    ];
    const share = (value) => (itineraries ? (value / itineraries) * 100 : 0);

    return `<div class="summary">`
        + `<div class="summary-block">`
        + `<span class="summary-value">${fmt(airborne + onGround)}</span><span class="summary-label">Tracked flights</span>`
        + `<div class="summary-sub">${fmt(airborne)} in the air · ${fmt(onGround)} on the ground</div>`
        + `</div>`
        + `<div class="summary-block">`
        + `<span class="summary-value">${fmt(itineraries)}</span><span class="summary-label">Passenger itineraries</span>`
        + `<div class="stack" role="img" aria-label="${parts.map((p) => `${p.label} ${fmt(p.value)}`).join(', ')}">`
        + parts.filter((p) => p.value > 0).map((p) => `<span style="width:${share(p.value)}%;background:${p.color}"></span>`).join('')
        + `</div>`
        + parts.map((p) => `<div class="row"><span>${legendDot(p.color)}${p.label}</span><span class="num">${fmt(p.value)}</span></div>`).join('')
        + `</div>`
        + `</div>`;
}

// --- Events: each VATSIM event's passengers, so what's left to fly is plain to see ---

const EVENT_PARTS = [
    { key: 'completed', label: 'Flown', color: '#22c55e' },
    { key: 'boarded', label: 'On a flight', color: '#7dd3fc' },
    { key: 'waiting', label: 'Left to fly', color: '#fbbf24' },
    { key: 'cancelled', label: 'Cancelled', color: '#ef4444' },
];

function zulu(iso) {
    const d = new Date(iso);
    return `${String(d.getUTCHours()).padStart(2, '0')}${String(d.getUTCMinutes()).padStart(2, '0')}Z`;
}

function untilText(iso) {
    const minutes = Math.max(0, Math.round((new Date(iso) - Date.now()) / 60000));
    if (minutes < 60) return `${minutes}m`;
    const hours = Math.floor(minutes / 60);
    return hours < 24 ? `${hours}h ${String(minutes % 60).padStart(2, '0')}m` : `${Math.floor(hours / 24)}d ${hours % 24}h`;
}

function eventPhaseText(e) {
    switch (e.phase) {
        case 'upcoming': return `Starts ${zulu(e.start_at)} · passengers appear from ${zulu(e.generate_from)} (in ${untilText(e.generate_from)})`;
        case 'building': return `Starts ${zulu(e.start_at)} · boarding opens ${zulu(e.boardable_from)} (in ${untilText(e.boardable_from)})`;
        case 'boarding': return `Boarding now · starts ${zulu(e.start_at)} (in ${untilText(e.start_at)})`;
        case 'running': return `Running until ${zulu(e.end_at)} (${untilText(e.end_at)} left)`;
        case 'finished': return `Finished ${zulu(e.end_at)} · anyone still waiting is cancelled at ${zulu(e.cancels_at)}`;
        default: return `${zulu(e.start_at)}–${zulu(e.end_at)}`;
    }
}

function eventHtml(e) {
    const t = e.totals;
    const notMade = Math.max(0, t.target - t.generated);
    const whole = Math.max(t.target, t.generated);
    const parts = EVENT_PARTS.map((p) => ({ ...p, value: t[p.key] })).filter((p) => p.value > 0 || p.key === 'waiting');
    const share = (value) => (whole ? Math.min(100, (value / whole) * 100) : 0);
    const name = e.link
        ? `<a href="${esc(e.link)}" target="_blank" rel="noopener">${esc(e.name)}</a>`
        : esc(e.name);

    const trips = e.trips.map((trip) => {
        const done = trip.completed + trip.boarded;
        const tripWhole = Math.max(trip.target, trip.generated);
        return `<div class="event-trip">`
            + `<div class="row"><span><a href="#" class="icao" data-icao="${esc(trip.dep)}">${esc(trip.dep)}</a> → <a href="#" class="icao" data-icao="${esc(trip.arr)}">${esc(trip.arr)}</a></span>`
            + `<span class="num"><strong>${fmt(trip.waiting)}</strong> left${done ? ` <span class="panel-muted">· ${fmt(trip.completed)} flown${trip.boarded ? `, ${fmt(trip.boarded)} on board` : ''}</span>` : ''}</span></div>`
            + `<div class="stack thin">`
            + EVENT_PARTS.filter((p) => trip[p.key] > 0).map((p) => `<span style="width:${tripWhole ? Math.min(100, (trip[p.key] / tripWhole) * 100) : 0}%;background:${p.color}"></span>`).join('')
            + `</div>`
            + (trip.route ? `<div class="summary-sub event-route">${esc(trip.route)}</div>` : '')
            + `</div>`;
    }).join('');

    const notMadeRow = notMade > 0 && e.phase !== 'finished'
        ? `<div class="row"><span>${legendDot('#334155')}Still to appear</span><span class="num">${fmt(notMade)}</span></div>`
        : '';

    return `<div class="summary-block event-block">`
        + `<div class="event-name">${name}</div>`
        + `<div class="summary-sub">${eventPhaseText(e)}</div>`
        + (e.phase === 'upcoming'
            ? `<div class="row panel-muted"><span>${fmt(t.target)} passengers over ${e.trips.length} trips</span></div>`
            : `<span class="summary-value">${fmt(t.waiting)}</span><span class="summary-label">left to fly</span>`
                + `<div class="stack" role="img" aria-label="${parts.map((p) => `${p.label} ${fmt(p.value)}`).join(', ')}${notMade ? `, still to appear ${fmt(notMade)}` : ''}">`
                + parts.filter((p) => p.value > 0).map((p) => `<span style="width:${share(p.value)}%;background:${p.color}"></span>`).join('')
                + `</div>`
                + parts.map((p) => `<div class="row"><span>${legendDot(p.color)}${p.label}</span><span class="num">${fmt(p.value)}</span></div>`).join('')
                + notMadeRow
                + `<details class="event-trips" data-event="${Number(e.id)}"${(eventTripsOpen.get(Number(e.id)) ?? e.trips.length <= 6) ? ' open' : ''}><summary>${e.trips.length} trip${e.trips.length === 1 ? '' : 's'}</summary>${trips}</details>`)
        + `</div>`;
}

function eventsHtml() {
    if (!liveEvents.length) return '';

    return `<div class="heading">Events</div>${liveEvents.map(eventHtml).join('')}`;
}

// "More stats": the itineraries generated lately, by how they've got on - like the itineraries block above it. Those
// waiting to start or on a flight are one row, "Still under way": the block above splits them up.
function moreStatsHtml() {
    const s = itineraryStats;
    let body = '<div class="row panel-muted"><span>Loading…</span></div>';

    if (s) {
        const parts = [
            { label: 'Reached their destination', value: s.completed, color: '#22c55e' },
            { label: 'At a stop, part way there', value: s.at_stop, color: '#a78bfa' },
            // Waiting to start or on a flight - the block above splits these up
            { label: 'Still under way', value: s.not_started + s.on_flight, color: '#64748b' },
            { label: 'Stranded', value: s.stranded, color: '#ef4444' },
            { label: 'Cancelled', value: s.cancelled, color: '#f97316' },
        ];
        const share = (value) => (s.generated ? (value / s.generated) * 100 : 0);

        body = `<div class="summary-block">`
            + `<span class="summary-value">${fmt(s.generated)}</span><span class="summary-label">Itineraries generated</span>`
            + `<div class="summary-sub">in the last ${s.hours === 168 ? '7 days' : `${s.hours} hours`}</div>`
            + `<div class="stack" role="img" aria-label="${parts.map((p) => `${p.label} ${fmt(p.value)}`).join(', ')}">`
            + parts.filter((p) => p.value > 0).map((p) => `<span style="width:${share(p.value)}%;background:${p.color}"></span>`).join('')
            + `</div>`
            + parts.map((p) => `<div class="row"><span>${legendDot(p.color)}${p.label}</span><span class="num">${fmt(p.value)}</span></div>`).join('')
            + `</div>`;
    }

    const range = [[24, '24 hours'], [168, '7 days']].map(([hours, label]) => (
        `<button type="button" class="stats-range${moreStatsHours === hours ? ' active' : ''}" data-hours="${hours}" aria-pressed="${moreStatsHours === hours}">${label}</button>`
    )).join('');

    return `<details class="layers more-stats" ${moreStatsOpen ? 'open' : ''}><summary class="heading">More stats</summary>`
        + `<div class="stats-ranges" role="group" aria-label="Period">${range}</div>${body}</details>`;
}

async function loadItineraryStats() {
    const hours = moreStatsHours;
    const stats = await fetchJson(`${LIVE_ITINERARY_STATS_URL}?hours=${hours}`);
    if (hours !== moreStatsHours) return; // switched again while this loaded
    itineraryStats = stats;
    renderStats();
}

// <details> doesn't bubble its toggle, hence the capture
function onStatsToggle(e) {
    if (e.target.matches?.('details.event-trips')) {
        eventTripsOpen.set(Number(e.target.dataset.event), e.target.open);
        return;
    }
    if (!e.target.matches?.('details.more-stats')) return;
    if (moreStatsOpen === e.target.open) return; // a re-render, not the user
    moreStatsOpen = e.target.open;
    if (moreStatsOpen) loadItineraryStats();
}

function renderStats() {
    const stats = document.getElementById('stats-body');
    if (!stats) return;

    const onBoard = (features) => features.reduce((sum, f) => sum + Number(f.properties.manifest_count ?? 0), 0);
    const airborne = flightsData.features.length;
    const onGround = groundFlights.length;
    const flying = onBoard(flightsData.features);
    const boardedOnGround = onBoard(groundFlights); // doors closed or taxiing in
    const waiting = airportsData.features.reduce((sum, f) => sum + Number(f.properties.passengers_total ?? 0), 0);

    // Deliberately no tier color on the bars - this list ranks *live*
    // traffic right now, a different signal from the 8-week tier.
    const topAirports = [...airportsData.features]
        .filter((f) => f.properties.total > 0)
        .sort((a, b) => b.properties.total - a.properties.total)
        .slice(0, 12);
    const top = topAirports[0]?.properties.total ?? 1;

    const rows = topAirports.length
        ? topAirports.map((f, i) => (
            `<div class="bar-row" style="--share:${Math.round((f.properties.total / top) * 100)}%">`
            + `<span><span class="rank">${i + 1}</span><a href="#" class="icao" data-icao="${esc(f.properties.icao)}">${esc(f.properties.icao)}</a></span>`
            + `<span class="num">${legendDot(DEPARTURE_COLOR)}${f.properties.departures} ${legendDot(ARRIVAL_COLOR)}${f.properties.arrivals}</span>`
            + `</div>`
        )).join('')
        : '<div class="row panel-muted"><span>Nothing flying right now</span></div>';

    const tiers = [1, 2, 3, 4, 5].map((tier) => `<span>${legendDot(TIER_COLOR_HEX[tier])}T${tier}</span>`).join('');

    stats.innerHTML = `
        ${summaryHtml({ airborne, onGround, waiting, boardedOnGround, flying })}
        ${eventsHtml()}
        ${moreStatsHtml()}
        <div class="heading">Busiest right now</div>
        ${rows}
        <div class="heading">Aircraft</div>
        <div class="aircraft-legend">
            <span>${legendDot(TRACKED_LOADED_COLOR)}Carrying passengers</span>
            <span>${legendDot(TRACKED_EMPTY_COLOR)}Tracked, no passengers</span>
            <span>${legendDot(UNTRACKED_COLOR)}Not tracked (joined in the air)</span>
        </div>
        <div class="heading">Airport tiers</div>
        <div class="tier-legend">${tiers}</div>
    `;
}

function flyToAirport(icao) {
    const coords = airportCoords(icao);
    if (!coords) return;

    map.flyTo({ center: coords, zoom: Math.max(map.getZoom(), 6.5), duration: 1400, essential: true });
    selectAirport(icao);
}

function onStatsClick(e) {
    const range = e.target.closest('button.stats-range');
    if (range) {
        moreStatsHours = Number(range.dataset.hours);
        itineraryStats = null; // "Loading…" until the new period arrives
        renderStats();
        loadItineraryStats();
        return;
    }

    const link = e.target.closest('a.icao');
    if (!link) return;
    e.preventDefault();
    flyToAirport(link.dataset.icao);
}

// "Most travelled", sorted by the server (MapController::liveMostTravelled).
let mostTravelled = [];
let mostTravelledAt = 0;

// Only while its panel is open, and at most once a minute: it changes slowly.
async function loadMostTravelled(force = false) {
    const panel = document.getElementById('travelled-panel');
    if (!panel || panel.classList.contains('minimized')) return;
    if (!force && performance.now() - mostTravelledAt < MOST_TRAVELLED_EVERY_MS) return;

    mostTravelledAt = performance.now();
    mostTravelled = await fetchJson(LIVE_MOST_TRAVELLED_URL).catch(() => mostTravelled);
    if (ctx.alive()) renderMostTravelled();
}

function renderMostTravelled() {
    const body = document.getElementById('travelled-panel-body');
    if (!body) return;

    const top = mostTravelled[0]?.flights ?? 1;

    body.innerHTML = mostTravelled.length
        ? mostTravelled.map((p, i) => (
            `<div class="bar-row" style="--share:${Math.round((p.flights / top) * 100)}%">`
            + `<span><span class="rank">${i + 1}</span><a href="#" class="pax-link" data-id="${Number(p.id)}">${esc(p.name)}</a></span>`
            + `<span class="num">${p.flights} ✈</span>`
            + `</div>`
        )).join('')
        : '<div class="row panel-muted"><span>No completed flights yet</span></div>';
}

// #passenger-panel shares this side of the screen, so opening it tucks this away.
function minimizeTravelledPanel() {
    const panel = document.getElementById('travelled-panel');
    if (!panel) return;

    panel.classList.add('minimized');

    try {
        localStorage.setItem(TRAVELLED_PANEL_MINIMIZED_KEY, '1');
    } catch {
        // Fine to just not persist it.
    }
}

// Remembered in this browser only.
function initTravelledPanelToggle() {
    const panel = document.getElementById('travelled-panel');
    const toggle = document.getElementById('travelled-panel-toggle');
    if (!panel || !toggle) return;

    // Closed by default - only stays open across a reload if the viewer
    // has explicitly expanded it before (a stored '0').
    let minimized = true;
    try {
        const stored = localStorage.getItem(TRAVELLED_PANEL_MINIMIZED_KEY);
        minimized = stored === null ? true : stored === '1';
    } catch {
        // Private browsing / storage blocked - just default to closed.
    }
    panel.classList.toggle('minimized', minimized);

    toggle.addEventListener('click', () => {
        minimized = panel.classList.toggle('minimized');
        if (!minimized) loadMostTravelled(true);
        try {
            localStorage.setItem(TRAVELLED_PANEL_MINIMIZED_KEY, minimized ? '1' : '0');
        } catch {
            // Fine to just not persist it.
        }
    }, { signal: ctx.signal });
}

// --- What's shown on the map, chosen by the viewer ---

// Saved per browser only - purely a display preference, never sent anywhere.
const DEFAULT_LAYER_SETTINGS = {
    airports: true,
    tiers: [1, 2, 3, 4, 5],
    tierColours: true,
    airportLabels: true,
    waitingBadges: true,
    aircraft: true,
    untracked: true,
    aircraftBadges: true,
    callsigns: true,
    fir: true,
    stats: true,
};

const LAYER_TOGGLES = [
    ['Airports', [
        ['airports', 'Airports'],
        ['tierColours', 'Colour by tier'],
        ['airportLabels', 'Airport codes'],
        ['waitingBadges', 'Passengers waiting'],
    ]],
    ['Aircraft', [
        ['aircraft', 'Aircraft'],
        ['untracked', 'Aircraft not tracked'],
        ['aircraftBadges', 'Passengers on board'],
        ['callsigns', 'Callsigns'],
    ]],
    ['Other', [
        ['fir', 'FIR boundaries'],
        ['stats', 'Live stats'],
    ]],
];

const NEUTRAL_AIRPORT_COLOR = '#94a3b8';

function loadLayerSettings() {
    try {
        const stored = JSON.parse(localStorage.getItem(LAYER_SETTINGS_KEY) ?? 'null');
        if (!stored || typeof stored !== 'object') return { ...DEFAULT_LAYER_SETTINGS };

        const merged = { ...DEFAULT_LAYER_SETTINGS, ...stored };
        if (!Array.isArray(merged.tiers)) merged.tiers = DEFAULT_LAYER_SETTINGS.tiers;

        return merged;
    } catch {
        return { ...DEFAULT_LAYER_SETTINGS };
    }
}

let layerSettings = loadLayerSettings();

function saveLayerSettings() {
    try {
        localStorage.setItem(LAYER_SETTINGS_KEY, JSON.stringify(layerSettings));
    } catch {
        // Fine to just not persist it.
    }
}

function setVisible(layerId, visible) {
    if (map.getLayer(layerId)) map.setLayoutProperty(layerId, 'visibility', visible ? 'visible' : 'none');
}

function setFilter(layerId, filter) {
    if (map.getLayer(layerId)) map.setFilter(layerId, filter);
}

function applyLayerSettings() {
    const s = layerSettings;
    const focus = selectionFocus();
    const tierFilter = focus
        ? ['in', ['get', 'icao'], ['literal', focus.icaos]]
        : ['in', ['coalesce', ['get', 'tier'], 5], ['literal', s.tiers]];
    const trackedOnly = focus
        ? ['in', ['get', 'callsign'], ['literal', focus.callsigns]]
        : (s.untracked ? null : ['==', ['get', 'connected_on_ground'], true]);
    const withTracked = (filter) => (trackedOnly ? ['all', filter, trackedOnly] : filter);

    for (const id of ['airports-glow', 'airports-circles']) {
        setVisible(id, s.airports || focus !== null);
        setFilter(id, tierFilter);
        if (map.getLayer(id)) map.setPaintProperty(id, 'circle-color', s.tierColours ? TIER_COLORS : NEUTRAL_AIRPORT_COLOR);
    }

    setVisible('airports-labels', s.airportLabels || focus !== null);
    setFilter('airports-labels', tierFilter);
    setVisible('airports-passenger-badge', s.waitingBadges);
    setFilter('airports-passenger-badge', ['all', ['>', ['get', 'passengers_total'], 0], tierFilter]);

    setVisible('live-flights-symbols', s.aircraft || focus !== null);
    setFilter('live-flights-symbols', trackedOnly);
    setVisible('live-flights-labels', (s.aircraft && s.callsigns) || focus !== null);
    setFilter('live-flights-labels', trackedOnly);
    setVisible('live-flights-passenger-badge', s.aircraft && s.aircraftBadges);
    setFilter('live-flights-passenger-badge', withTracked(['>', ['get', 'manifest_count'], 0]));

    setVisible('fir-boundaries-lines', s.fir);

    const statsBody = document.getElementById('stats-body');
    if (statsBody) statsBody.hidden = !s.stats;
}

// The change listener is bound once here, not in renderLayersSection, which
// runs again on "Show everything".
function initLayersSection() {
    const section = document.getElementById('layers-section');
    if (!section) return;

    section.addEventListener('change', (e) => {
        const input = e.target;
        if (input.dataset.layer) {
            layerSettings[input.dataset.layer] = input.checked;
        } else if (input.dataset.tier) {
            const tier = Number(input.dataset.tier);
            layerSettings.tiers = input.checked
                ? [...new Set([...layerSettings.tiers, tier])].sort()
                : layerSettings.tiers.filter((t) => t !== tier);
        } else {
            return;
        }

        saveLayerSettings();
        applyLayerSettings();
    });

    renderLayersSection();
}

function renderLayersSection() {
    const section = document.getElementById('layers-section');
    if (!section) return;

    let open = false;
    try {
        open = localStorage.getItem(LAYERS_OPEN_KEY) === '1';
    } catch {
        // Closed by default.
    }

    const check = (key, label) => `<label class="layer-toggle"><input type="checkbox" data-layer="${key}" ${layerSettings[key] ? 'checked' : ''}> ${label}</label>`;
    const tiers = [1, 2, 3, 4, 5]
        .map((tier) => `<label class="layer-toggle tier"><input type="checkbox" data-tier="${tier}" ${layerSettings.tiers.includes(tier) ? 'checked' : ''}> ${legendDot(TIER_COLOR_HEX[tier])}T${tier}</label>`)
        .join('');

    const groups = LAYER_TOGGLES.map(([heading, toggles]) => `<div class="layer-group"><div class="layer-group-heading">${heading}</div>`
        + toggles.map(([key, label]) => check(key, label)).join('')
        + (heading === 'Airports' ? `<div class="layer-tiers" title="Which airport tiers to show">${tiers}</div>` : '')
        + `</div>`).join('');

    section.innerHTML = `<details class="layers" ${open ? 'open' : ''}><summary class="heading">Map layers</summary>${groups}`
        + `<a href="#" class="layers-reset">Show everything</a></details>`;

    section.querySelector('details')?.addEventListener('toggle', (e) => {
        try {
            localStorage.setItem(LAYERS_OPEN_KEY, e.target.open ? '1' : '0');
        } catch {
            // Fine to just not persist it.
        }
    });

    section.querySelector('.layers-reset')?.addEventListener('click', (e) => {
        e.preventDefault();
        layerSettings = { ...DEFAULT_LAYER_SETTINGS };
        saveLayerSettings();
        applyLayerSettings();
        renderLayersSection();
    });

}

export async function mount(context) {
    ctx = context;
    map = ctx.map;
    selection = null;
    moreStatsOpen = false;
    manifestTableState = null;

    const stats = document.getElementById('stats');
    stats.innerHTML = '<div id="stats-body"></div><div id="layers-section"></div>';
    stats.addEventListener('toggle', onStatsToggle, { capture: true, signal: ctx.signal });
    stats.addEventListener('click', onStatsClick, { signal: ctx.signal });

    initTravelledPanelToggle();
    initLayersSection();

    addAirportsLayer(map, {
        onClick: (feature) => selectAirport(feature.properties.icao),
        popupHtml: airportPopupHtml,
        // A fixed real-world radius (tier-dependent) rather than a flat
        // pixel size - see TIER_RADIUS_EXPRESSION in map-base.js.
        radiusExpression: TIER_RADIUS_EXPRESSION,
        colorExpression: TIER_COLORS,
    });

    const linkColor = ['match', ['get', 'kind'], 'departure', DEPARTURE_COLOR, 'arrival', ARRIVAL_COLOR, '#94a3b8'];

    map.addSource('airport-links', { type: 'geojson', data: emptyCollection() });
    map.addLayer({
        id: 'airport-links',
        type: 'line',
        source: 'airport-links',
        filter: ['==', ['get', 'part'], 'flown'],
        layout: { visibility: 'none', 'line-cap': 'round' },
        paint: { 'line-color': linkColor, 'line-width': 2, 'line-opacity': 0.9 },
    }, 'airports-glow');
    map.addLayer({
        id: 'airport-links-ahead',
        type: 'line',
        source: 'airport-links',
        filter: ['==', ['get', 'part'], 'ahead'],
        layout: { visibility: 'none' },
        paint: { 'line-color': linkColor, 'line-width': 1.6, 'line-opacity': 0.8, 'line-dasharray': [2, 2] },
    }, 'airports-glow');

    // A passenger's options (see buildOptionLines): the direct route solid coral, each route through a stop dashed in
    // a colour of its own (side by side where routes share a leg), thicker the likelier.
    map.addSource('passenger-options', { type: 'geojson', data: emptyCollection() });
    map.addLayer({
        id: 'passenger-options-routes',
        type: 'line',
        source: 'passenger-options',
        filter: ['==', ['get', 'part'], 'route'],
        layout: { 'line-cap': 'round' },
        paint: {
            'line-color': ['get', 'color'],
            'line-offset': ['get', 'offset'],
            'line-opacity': ['case', ['get', 'weak'], 0.45, 0.9],
            'line-width': ['interpolate', ['linear'], ['get', 'score'], 0, 1.4, 50, 2.4, 100, 3.6],
            'line-dasharray': [2, 1.2],
        },
    }, 'airports-glow');
    map.addLayer({
        id: 'passenger-options-direct',
        type: 'line',
        source: 'passenger-options',
        filter: ['==', ['get', 'part'], 'direct'],
        layout: { 'line-cap': 'round' },
        paint: { 'line-color': OPTION_DIRECT_COLOR, 'line-width': 3.2, 'line-opacity': 0.95 },
    }, 'airports-glow');

    // Each stop's place in boarding's order of choice (see buildOptionLines)
    map.addLayer({
        id: 'passenger-options-choices',
        type: 'symbol',
        source: 'passenger-options',
        filter: ['==', ['get', 'part'], 'choice'],
        layout: {
            'text-field': ['get', 'label'],
            'text-font': ['DIN Pro Bold', 'Arial Unicode MS Bold'],
            'text-size': 12,
            'text-anchor': 'bottom',
            'text-offset': [0, -1.6],
            'text-allow-overlap': true,
            'text-ignore-placement': true,
        },
        paint: { 'text-color': '#05101F', 'text-halo-color': '#FBBF24', 'text-halo-width': 3 },
    });

    // How often each option leg has been flown, at its midpoint
    map.addLayer({
        id: 'passenger-options-labels',
        type: 'symbol',
        source: 'passenger-options',
        filter: ['!=', ['get', 'part'], 'choice'],
        layout: {
            'symbol-placement': 'line-center',
            'text-field': ['get', 'label'],
            'text-font': ['DIN Pro Medium', 'Arial Unicode MS Regular'],
            'text-size': 11.5,
            'text-allow-overlap': true,
            'text-ignore-placement': true,
        },
        paint: {
            'text-color': ['match', ['get', 'part'], 'direct', OPTION_DIRECT_COLOR, '#EEF2FB'],
            'text-halo-color': 'rgba(5, 12, 24, 0.95)',
            'text-halo-width': 2,
        },
    });

    // The selected passenger's trip (see buildPassengerRoute): flown solid,
    // the flight they're on dashed ahead of the aircraft, the rest dotted.
    map.addSource('passenger-route', { type: 'geojson', data: emptyCollection() });
    map.addLayer({
        id: 'passenger-route-flown',
        type: 'line',
        source: 'passenger-route',
        filter: ['==', ['get', 'part'], 'flown'],
        layout: { 'line-cap': 'round' },
        paint: { 'line-color': PASSENGER_ROUTE_COLOR, 'line-width': 2.6, 'line-opacity': 0.95 },
    }, 'airports-glow');
    map.addLayer({
        id: 'passenger-route-ahead',
        type: 'line',
        source: 'passenger-route',
        filter: ['==', ['get', 'part'], 'ahead'],
        paint: { 'line-color': PASSENGER_ROUTE_COLOR, 'line-width': 2.2, 'line-opacity': 0.9, 'line-dasharray': [2, 1.6] },
    }, 'airports-glow');
    map.addLayer({
        id: 'passenger-route-onward',
        type: 'line',
        source: 'passenger-route',
        filter: ['==', ['get', 'part'], 'onward'],
        layout: { 'line-cap': 'round' },
        paint: { 'line-color': '#cbd5e1', 'line-width': 1.8, 'line-opacity': 0.75, 'line-dasharray': [0.1, 2.2] },
    }, 'airports-glow');

    addGaugeImages();

    // Airports with anyone waiting get a gauge above their circle: the count in the middle, and an amber ring
    // that fills as the airport nears how many its tier can hold (TIER_CAPS) - by regular passengers only, as event
    // passengers don't count towards it.
    const tierCap = ['match', ['get', 'tier'], ...[1, 2, 3, 4].flatMap((t) => [t, Number(TIER_CAPS[t] ?? 1)]), Number(TIER_CAPS[5] ?? 1)];
    map.addLayer({
        id: 'airports-passenger-badge',
        type: 'symbol',
        source: 'airports',
        filter: ['>', ['get', 'passengers_total'], 0],
        layout: {
            'icon-image': gaugeImage('waiting', ['coalesce', ['get', 'passengers_regular'], ['get', 'passengers_total']], tierCap),
            'icon-offset': [0, -26],
            'icon-allow-overlap': true,
            'icon-ignore-placement': true,
            'text-field': shortCount(['get', 'passengers_total']),
            'text-size': 10,
            'text-font': ['DIN Pro Bold', 'Arial Unicode MS Bold'],
            'text-offset': [0, -2.6],
            'text-allow-overlap': true,
            'text-ignore-placement': true,
            'symbol-sort-key': ['-', 0, ['get', 'passengers_total']],
        },
        paint: {
            'text-color': '#fdf6e3',
        },
    });

    const [loadedIcon, emptyIcon, untrackedIcon] = await Promise.all([
        loadAircraftIcon(TRACKED_LOADED_COLOR),
        loadAircraftIcon(TRACKED_EMPTY_COLOR),
        loadAircraftIcon(UNTRACKED_COLOR),
    ]);
    map.addImage('aircraft-loaded', loadedIcon, { pixelRatio: 2 });
    map.addImage('aircraft-tracked', emptyIcon, { pixelRatio: 2 });
    map.addImage('aircraft-untracked', untrackedIcon, { pixelRatio: 2 });

    // Only airborne flights get an icon; ones on the ground are in the airport popup.
    map.addSource('live-flights', { type: 'geojson', data: emptyCollection() });

    map.addLayer({
        id: 'live-flights-symbols',
        type: 'symbol',
        source: 'live-flights',
        layout: {
            'icon-image': [
                'case',
                ['!', ['get', 'connected_on_ground']], 'aircraft-untracked',
                ['>', ['get', 'manifest_count'], 0], 'aircraft-loaded',
                'aircraft-tracked',
            ],
            // A little larger as you zoom in, and the ones carrying
            // passengers a touch larger than the rest.
            'icon-size': ['interpolate', ['linear'], ['zoom'],
                2, ['case', ['>', ['get', 'manifest_count'], 0], 0.62, 0.5],
                8, ['case', ['>', ['get', 'manifest_count'], 0], 1.05, 0.9],
            ],
            'icon-rotate': ['get', 'heading'],
            'icon-rotation-alignment': 'map',
            'icon-pitch-alignment': 'map',
            'icon-allow-overlap': true,
            'symbol-sort-key': ['get', 'manifest_count'],
        },
    });

    // Callsigns once zoomed in enough to read them.
    map.addLayer({
        id: 'live-flights-labels',
        type: 'symbol',
        source: 'live-flights',
        minzoom: 5.5,
        layout: {
            'text-field': ['get', 'callsign'],
            'text-font': ['DIN Pro Medium', 'Arial Unicode MS Regular'],
            'text-size': 10.5,
            'text-offset': [0, 1.5],
            'text-anchor': 'top',
            'text-optional': true,
        },
        paint: {
            'text-color': '#9fc3e6',
            'text-halo-color': 'rgba(5, 12, 24, 0.9)',
            'text-halo-width': 1.2,
        },
    });

    // A loaded aircraft's gauge, beside it: how many are on board, and a ring filling as its seats do. A fixed
    // screen-space offset (not tied to icon-rotate), so it stays legible whatever the heading.
    map.addLayer({
        id: 'live-flights-passenger-badge',
        type: 'symbol',
        source: 'live-flights',
        filter: ['>', ['get', 'manifest_count'], 0],
        layout: {
            'icon-image': gaugeImage('seats', ['get', 'manifest_count'], ['get', 'capacity']),
            'icon-offset': [24, -16],
            'icon-allow-overlap': true,
            'icon-ignore-placement': true,
            'text-field': shortCount(['get', 'manifest_count']),
            'text-size': 10,
            'text-font': ['DIN Pro Bold', 'Arial Unicode MS Bold'],
            'text-offset': [2.4, -1.6],
            'text-allow-overlap': true,
            'text-ignore-placement': true,
        },
        paint: {
            'text-color': '#eef6ff',
        },
    });

    map.on('click', 'live-flights-symbols', (e) => {
        const feature = e.features[0];
        const p = feature.properties;

        selectAircraft(p.callsign);

        new mapboxgl.Popup({ offset: 14 })
            .setLngLat(feature.geometry.coordinates)
            .setHTML(aircraftPopupHtml(p))
            .addTo(map);
    });

    map.on('mouseenter', 'live-flights-symbols', () => (map.getCanvas().style.cursor = 'pointer'));
    map.on('mouseleave', 'live-flights-symbols', () => (map.getCanvas().style.cursor = ''));

    // Clicking empty map background (i.e. not an airport or an aircraft)
    // clears the current selection/links.
    map.on('click', (e) => {
        const hits = map.queryRenderedFeatures(e.point, {
            layers: ['airports-circles', 'airports-labels', 'airports-passenger-badge', 'live-flights-symbols', 'live-flights-passenger-badge'],
        });
        if (hits.length === 0) {
            clearSelection();
        }
    });

    applyLayerSettings();

    let refreshing = false;
    const refresh = async () => {
        // Nothing to see in a hidden tab; it catches up when shown again. One refresh at a time.
        if (document.hidden || refreshing) return;
        refreshing = true;

        let flights, from, airports, passengers, events;
        try {
            [{ flights, from }, airports, passengers, events] = await Promise.all([
                fetchFlights(),
                fetchJson(LIVE_AIRPORTS_URL),
                fetchJson(LIVE_PASSENGERS_URL),
                fetchJson(LIVE_EVENTS_URL).catch(() => ({ events: [] })),
            ]);
        } catch {
            return; // try again next time
        } finally {
            refreshing = false;
        }
        if (!ctx.alive()) return;

        groundFlights = flights.features.filter((f) => f.properties.status === 'on_ground');
        polledFlights = flights.features.filter((f) => f.properties.status !== 'on_ground');
        polledAt = from;
        flightsData = { ...flights, features: polledFlights };
        airportsData = attachLatProperty(mergeAirportPassengers(airports, passengers));
        liveEvents = events?.events ?? [];

        map.getSource('live-flights')?.setData(flightsData);
        glide();
        map.getSource('airports')?.setData(airportsData);

        applySelection();
        renderStats();
        loadMostTravelled();

        if (moreStatsOpen) loadItineraryStats();
    };

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refresh();
    }, { signal: ctx.signal });

    // A passenger linked from the console (live#passenger=123), with their options on show (live#passenger=123&options)
    const linked = /^#passenger=(\d+)(&options)?$/.exec(window.location.hash);

    refresh().then(() => {
        if (!linked) return;
        selectPassenger(linked[1]).then(() => {
            if (linked[2]) showPassengerOptions(linked[1]);
        });
    });
    ctx.every(refresh, POLL_MS);
    ctx.every(glide, GLIDE_TICK_MS);
    ctx.every(showDelay, 1000);
}
