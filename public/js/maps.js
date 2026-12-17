import { createMap, addFirBoundariesLayer, scopedMap } from './map-base.js';

// The four maps share one Mapbox map (one map load); the nav swaps which view is drawn on it.
const VIEWS = {
    live: { title: 'Live Map', load: () => import('./live.js') },
    'past-flights': { title: 'All History', load: () => import('./past-flights.js') },
    recent: { title: 'Last 8 Weeks', load: () => import('./recent.js') },
    heatmap: { title: 'Heatmap', load: () => import('./heatmap.js') },
};

const map = createMap('map');
const navLinks = [...document.querySelectorAll('#map-nav [data-view]')];

let current = null;
let showing = 0;

// Popups belong to the view that opened them, and close when it goes.
const addPopup = mapboxgl.Popup.prototype.addTo;
mapboxgl.Popup.prototype.addTo = function (target) {
    current?.popups.add(this);

    return addPopup.call(this, target.unscoped ?? target);
};

function viewForPath(pathname) {
    return navLinks.find((link) => new URL(link.href).pathname === pathname)?.dataset.view;
}

function markActive(name) {
    for (const link of navLinks) {
        const active = link.dataset.view === name;
        link.classList.toggle('active', active);
        if (active) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    }
}

async function show(name) {
    if (!VIEWS[name] || current?.name === name) return;

    const ticket = ++showing;
    current?.dispose();
    current = null;

    document.body.dataset.view = name;
    document.title = `OzPax — ${VIEWS[name].title}`;
    markActive(name);
    document.getElementById('stats').innerHTML = '';

    const module = await VIEWS[name].load();
    if (ticket !== showing) return;

    const scope = scopedMap(map);
    const controller = new AbortController();
    const timers = [];
    let alive = true;

    const view = {
        name,
        popups: new Set(),
        dispose() {
            alive = false;
            controller.abort();
            timers.forEach(clearInterval);
            view.popups.forEach((popup) => popup.remove());
            scope.dispose();
        },
    };
    current = view;

    await module.mount({
        map: scope.map,
        signal: controller.signal,
        alive: () => alive,
        every: (fn, ms) => {
            if (alive) timers.push(setInterval(fn, ms));
        },
    });
}

document.getElementById('map-nav')?.addEventListener('click', (e) => {
    const link = e.target.closest('a[data-view]');
    if (!link || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

    e.preventDefault();
    if (link.dataset.view === current?.name) return;

    history.pushState(null, '', link.href);
    show(link.dataset.view);

    // Counted as a visit to that page, as opening it used to be (CountPageVisit)
    fetch(link.href, { method: 'HEAD', credentials: 'same-origin' }).catch(() => {});
});

window.addEventListener('popstate', () => {
    const name = viewForPath(window.location.pathname);
    if (name) show(name);
});

map.on('load', () => {
    addFirBoundariesLayer(map);
    show(document.body.dataset.view);
});
