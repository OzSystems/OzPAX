// The dashboard and My stats are two tabs of one page. Tabs swap in place; a year, a page of the log or a plan fetches
// only its own part of the page (DashboardController, X-Fragment). Without this script every link still works, as a page load.
import { startRouteMaps } from './route-map.js';

const panels = Object.fromEntries([...document.querySelectorAll('[data-panel]')].map((el) => {
    const swap = el.querySelector('[data-fragment]');

    return [new URL(el.dataset.url).pathname, { el, swap, fragment: swap.dataset.fragment, title: el.dataset.title, query: '' }];
}));

let pending = null;
panels[location.pathname].query = location.search;
const counted = new Set([location.pathname]);

function open(path) {
    for (const [key, panel] of Object.entries(panels)) panel.el.hidden = key !== path;
    document.title = `${panels[path].title} — OzPax`;

    for (const link of document.querySelectorAll('.tabs a, .account-menu-list a')) {
        if (link.pathname === path && link.origin === location.origin) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    }
}

// Show an address of this page: its tab, and its part fetched if it isn't the one already there
async function show(url, push) {
    const panel = panels[url.pathname];
    pending?.abort();
    pending = null;

    if (url.search !== panel.query) {
        const request = pending = new AbortController();
        panel.swap.setAttribute('aria-busy', 'true');

        try {
            const response = await fetch(url, { headers: { 'X-Fragment': panel.fragment }, signal: request.signal, cache: 'no-store' });
            if (!response.ok || response.redirected) throw new Error(`HTTP ${response.status}`);
            const html = await response.text();
            if (request.signal.aborted) return false;
            const unfolded = [...panel.swap.querySelectorAll('details[data-keep][open]')].map((el) => el.dataset.keep);
            panel.swap.innerHTML = html;
            for (const el of panel.swap.querySelectorAll('details[data-keep]')) el.open = unfolded.includes(el.dataset.keep);
            startRouteMaps();
            panel.query = url.search;
        } catch (e) {
            // Replaced by a newer click, or something only a page load can sort out (signed out, too many requests)
            if (!request.signal.aborted) location.assign(url);

            return false;
        } finally {
            if (pending === request || pending === null) panel.swap.removeAttribute('aria-busy');
        }
        pending = null;
    }

    if (push && url.href !== location.href) history.pushState(null, '', url);
    open(url.pathname);

    // Counted as a visit to that page, as opening it used to be (CountPageVisit)
    if (!counted.has(url.pathname)) {
        counted.add(url.pathname);
        fetch(url.origin + url.pathname, { method: 'HEAD', headers: { 'X-Fragment': panel.fragment } }).catch(() => {});
    }

    return true;
}

document.addEventListener('click', async (e) => {
    const link = e.target.closest('a[href]');
    if (!link || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    const url = new URL(link.href);
    const panel = panels[url.pathname];
    if (url.origin !== location.origin || !panel) return;

    e.preventDefault();
    link.closest('details.account-menu')?.removeAttribute('open');

    // A tab opens as it was left; a year or log page asks for its own
    const inside = link.closest('[data-fragment]');
    if (!inside) url.search = panel.query;

    if (await show(url, true)) {
        if (link.closest('.pager')) document.getElementById('flight-log')?.scrollIntoView();
        else if (!inside && !link.closest('.tabs')) window.scrollTo(0, 0);
    }
});

document.addEventListener('submit', async (e) => {
    const form = e.target.closest('[data-fragment="planner"] form');
    if (!form) return;

    e.preventDefault();
    const url = new URL(form.action);
    url.search = new URLSearchParams(new FormData(form));

    // The same search again is asked again: the passengers waiting change
    panels[url.pathname].query = null;
    if (await show(url, true)) document.querySelector('.plan-results h3')?.focus({ preventScroll: true });
});

startRouteMaps();

window.addEventListener('popstate', () => show(new URL(location.href), false));
