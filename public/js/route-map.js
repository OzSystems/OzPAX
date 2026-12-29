// The dashboard's route maps (resources/views/dashboard/map.blade.php). The page holds every airport and route at its
// true position; this works in screen pixels to push crowded airports apart, label them without overlaps, and zoom.
// All of it is worked out again for each zoom level, so zooming in puts spread-out airports back where they belong.
const BEND = 0.12; // how far a route bows out, as a share of its length
const GAP = 4; // pixels kept between two dots
const SMALL = 520; // a map narrower than this has smaller dots, and needs more of its width for labels
const FONT = 12;
const LABEL_WIDTH = (text) => text.length * 8.4 + 2;
const MAX_SCALE = 26; // pixels per map unit: about 50 nm across a phone
const FULL = { x: 0, y: 0, w: 1000, h: 560 }; // the whole drawing

const started = new WeakSet();

/** Pushes dots that touch apart, each staying as near its true place as it can. */
function spread(stops, scale) {
    for (const s of stops) [s.px, s.py] = [s.x * scale, s.y * scale];

    for (let round = 0; round < 80; round++) {
        let moved = false;

        for (let i = 0; i < stops.length; i++) {
            for (let j = i + 1; j < stops.length; j++) {
                const [a, b] = [stops[i], stops[j]];
                const need = a.r + b.r + GAP;
                let [dx, dy] = [b.px - a.px, b.py - a.py];
                let distance = Math.hypot(dx, dy);
                if (distance >= need) continue;
                if (distance < 0.01) [dx, dy, distance] = [Math.cos(i + j), Math.sin(i + j), 1];

                const push = (need - Math.min(distance, need)) / 2 + 0.05;
                a.px -= (dx / distance) * push;
                a.py -= (dy / distance) * push;
                b.px += (dx / distance) * push;
                b.py += (dy / distance) * push;
                moved = true;
            }
        }
        if (!moved) break;
    }

    return stops.some((s) => Math.hypot(s.px - s.x * scale, s.py - s.y * scale) > 5);
}

/** A free spot for each label: beside its dot, or further out on a short line. Busiest first; no room, no label. */
function placeLabels(stops, view) {
    const overlaps = (a, b) => a[0] < b[2] && a[2] > b[0] && a[1] < b[3] && a[3] > b[1];
    const taken = stops.map((s) => [s.px - s.r - 1, s.py - s.r - 1, s.px + s.r + 1, s.py + s.r + 1]);
    const labels = [];

    for (const s of stops) {
        if (s.px < view.left || s.px > view.right || s.py < view.top || s.py > view.bottom) continue;

        // Away from the neighbours, so a crowd's labels fan outwards; to the right if it has none
        let [ax, ay] = [0.02, 0];
        for (const o of stops) {
            const distance = Math.hypot(s.px - o.px, s.py - o.py);
            if (o !== s && distance < 110) {
                ax += (s.px - o.px) / distance ** 2;
                ay += (s.py - o.py) / distance ** 2;
            }
        }
        const away = Math.atan2(ay, ax);
        const width = LABEL_WIDTH(s.icao);
        let found = null;

        for (const reach of [3, 14, 26, 40]) {
            for (const turn of [0, 0.4, -0.4, 0.8, -0.8, 1.2, -1.2, 1.7, -1.7, 2.3, -2.3, 3.1]) {
                const [ux, uy] = [Math.cos(away + turn), Math.sin(away + turn)];
                // The box's near edge sits on the ray, whichever way that points
                const x = s.px + ux * (s.r + reach) + (ux - 1) / 2 * width;
                const y = s.py + uy * (s.r + reach) + (uy - 1) / 2 * FONT;
                const box = [x, y, x + width, y + FONT];
                if (box[0] < view.left + 4 || box[2] > view.right - 4 || box[1] < view.top + 4 || box[3] > view.bottom - 4) continue;
                if (taken.some((t) => overlaps(box, t))) continue;
                found = { stop: s, box, line: reach > 3 ? [s.px + ux * s.r, s.py + uy * s.r, s.px + ux * (s.r + reach - 1), s.py + uy * (s.r + reach - 1)] : null };
                break;
            }
            if (found) break;
        }

        if (found) {
            taken.push(found.box);
            labels.push(found);
        }
    }

    return labels;
}

function start(figure) {
    const svg = figure.querySelector('.map-frame > svg');
    const [x, y, w, h] = svg.getAttribute('viewBox').split(' ').map(Number);
    const home = { cx: x + w / 2, cy: y + h / 2 };
    const layer = svg.querySelector('.map-labels');
    const stops = [...svg.querySelectorAll('.stop')].map((el) => ({ el, icao: el.dataset.icao, full: Number(el.dataset.r), r: Number(el.dataset.r), x: Number(el.getAttribute('cx')), y: Number(el.getAttribute('cy')) }));
    const byIcao = Object.fromEntries(stops.map((s) => [s.icao, s]));
    const routes = [...svg.querySelectorAll('.route')].map((el) => ({ paths: el.querySelectorAll('path'), ends: el.dataset.ends.split(' '), line: el.dataset.line.split(' ').map(Number) }));
    const note = figure.querySelector('[data-spread]');
    const buttons = figure.querySelector('.map-zoom');

    let size = null; // of the map on screen
    let zoom = 1; // 1 shows every airport
    let centre = { ...home };
    let drawn = null; // the scale last laid out

    const fit = () => Math.min(size.width / w, size.height / h) * (size.width < SMALL ? 0.88 : 1);
    const scale = () => fit() * zoom;

    function layout() {
        const k = scale();
        const view = { left: centre.cx * k - size.width / 2, right: centre.cx * k + size.width / 2, top: centre.cy * k - size.height / 2, bottom: centre.cy * k + size.height / 2 };

        if (drawn !== k) {
            note.hidden = !spread(stops, k);
            for (const s of stops) {
                s.el.setAttribute('cx', s.px / k);
                s.el.setAttribute('cy', s.py / k);
                s.el.setAttribute('r', s.r / k);
            }
            for (const route of routes) {
                // An overseas end has no dot: it keeps its own place, off the edge
                const [ax, ay, bx, by] = [0, 1].flatMap((i) => {
                    const stop = byIcao[route.ends[i]];

                    return stop ? [stop.px / k, stop.py / k] : route.line.slice(i * 2, i * 2 + 2);
                });
                const d = `M${ax} ${ay}Q${(ax + bx) / 2 + (by - ay) * BEND} ${(ay + by) / 2 - (bx - ax) * BEND} ${bx} ${by}`;
                for (const path of route.paths) path.setAttribute('d', d);
            }
            drawn = k;
        }

        layer.innerHTML = placeLabels(stops, view).map(({ stop, box, line }) => (line ? `<path d="M${line[0] / k} ${line[1] / k}L${line[2] / k} ${line[3] / k}" />` : '')
            + `<text x="${(box[0] + box[2]) / 2 / k}" y="${(box[3] - 2) / k}" font-size="${FONT / k}" stroke-width="${3 / k}">${stop.icao}</text>`).join('');
    }

    function look() {
        const k = scale();
        svg.setAttribute('viewBox', `${centre.cx - size.width / k / 2} ${centre.cy - size.height / k / 2} ${size.width / k} ${size.height / k}`);
    }

    /** Zooms by a factor, keeping the place under (px, py) from the map's corner where it is. */
    function zoomBy(factor, px = size.width / 2, py = size.height / 2) {
        const before = scale();
        // Out as far as the whole country, in until neighbouring airfields are apart
        const least = Math.min(1, size.width / FULL.w / fit(), size.height / FULL.h / fit());
        zoom = Math.max(least, Math.min(Math.max(1, MAX_SCALE / fit()), zoom * factor));
        const after = scale();
        moveTo(centre.cx + (px - size.width / 2) * (1 / before - 1 / after), centre.cy + (py - size.height / 2) * (1 / before - 1 / after));
        svg.classList.toggle('zoomed', zoom > 1.01);
        layout();
    }

    function moveTo(cx, cy) {
        centre = {
            cx: Math.max(Math.min(FULL.x, x), Math.min(Math.max(FULL.x + FULL.w, x + w), cx)),
            cy: Math.max(Math.min(FULL.y, y), Math.min(Math.max(FULL.y + FULL.h, y + h), cy)),
        };
        look();
    }

    buttons.hidden = false;
    buttons.addEventListener('click', (e) => {
        const what = e.target.closest('button')?.dataset.zoom;
        if (what === 'reset') {
            centre = { ...home };
            zoomBy(1 / zoom);
            moveTo(home.cx, home.cy);
            layout();
        } else if (what) {
            zoomBy(what === 'in' ? 1.8 : 1 / 1.8);
        }
    });

    const at = (e) => {
        const box = svg.getBoundingClientRect();

        return [e.clientX - box.left, e.clientY - box.top];
    };
    svg.addEventListener('dblclick', (e) => zoomBy(1.8, ...at(e)));
    // Only with Ctrl (or a trackpad pinch, which reads the same), so scrolling the page never gets stuck on the map
    svg.addEventListener('wheel', (e) => {
        if (!e.ctrlKey) return;
        e.preventDefault();
        zoomBy(Math.exp(-e.deltaY / 300), ...at(e));
    }, { passive: false });

    const fingers = new Map();
    svg.addEventListener('pointerdown', (e) => {
        if (e.button !== 0) return;
        fingers.set(e.pointerId, at(e));
        svg.setPointerCapture(e.pointerId);
    });
    svg.addEventListener('pointermove', (e) => {
        const from = fingers.get(e.pointerId);
        if (!from) return;
        const to = at(e);
        const other = [...fingers].find(([id]) => id !== e.pointerId)?.[1];

        if (other) {
            zoomBy(Math.hypot(to[0] - other[0], to[1] - other[1]) / Math.max(1, Math.hypot(from[0] - other[0], from[1] - other[1])), ...other);
        } else {
            moveTo(centre.cx - (to[0] - from[0]) / scale(), centre.cy - (to[1] - from[1]) / scale());
        }
        fingers.set(e.pointerId, to);
    });
    const lift = (e) => {
        if (fingers.delete(e.pointerId)) layout();
    };
    svg.addEventListener('pointerup', lift);
    svg.addEventListener('pointercancel', lift);

    // Nothing to measure until its tab is open
    new ResizeObserver(() => {
        const { width, height } = svg.getBoundingClientRect();
        if (width === 0 || (size?.width === width && size.height === height)) return;
        size = { width, height };
        for (const s of stops) s.r = s.full * (width < SMALL ? 0.7 : 1);
        drawn = null;
        look();
        layout();
    }).observe(svg);
}

/** Starts every map on the page that isn't already; again after part of the page is swapped. */
export function startRouteMaps() {
    for (const figure of document.querySelectorAll('[data-route-map]')) {
        if (started.has(figure)) continue;
        started.add(figure);
        start(figure);
    }
}
