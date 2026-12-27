// The homepage's opening: a terminal of 500 passengers, the camera finding one of them, the logo drawn around them by
// a plane, then the logo shrinking to its place as the page comes in. It runs to the end once started. The page's head
// decides whether to play it (at most once in 6 hours per browser) and hides the page with the class 'intro' until then.
const TERMINAL = 1000, ZOOM = 2000, LOGO = 2000, PAGE = 1500; // ms each

const FOUND = TERMINAL + ZOOM; // the camera arrives
const DRAWN = FOUND + LOGO; // the logo is complete, still large
const TOTAL = DRAWN + PAGE;

const PEOPLE = 500;
const PAPER = [238, 242, 251], CORAL = [255, 138, 91], NAVY = [6, 10, 19];
const rgb = (c, alpha = 1) => `rgba(${c.map(Math.round).join(',')},${alpha})`;
const clamp = (v, low = 0, high = 1) => Math.max(low, Math.min(high, v));
const mix = (a, b, e) => a + (b - a) * e;
const zoomed = (a, b, e) => a * Math.pow(b / a, e);
const EASE_OUT = 'cubic-bezier(.2,.7,.2,1)';

const root = document.documentElement;
const hero = document.querySelector('.hero');
const lockup = hero?.querySelector('.lockup');
const mark = lockup?.querySelector('svg');
const name = lockup?.querySelector('h1');

if (root.classList.contains('intro') && mark && name) {
    root.classList.add('intro-on'); // tells the head this script is here

    // The name is measured, so its font should be there; a slow one isn't waited for
    Promise.race([document.fonts.load("600 48px 'Instrument Sans'", 'OzPax').catch(() => {}), new Promise((done) => setTimeout(done, 1000))])
        .then(play)
        .catch((e) => {
            root.classList.remove('intro', 'intro-on');
            throw e;
        });
}

/** The departure hall on a canvas. Returns a function drawing it at any moment; the one passenger ends at (centre, y), at scale unit. */
function terminal(canvas, { width, height, top, unit, y }) {
    const ratio = Math.min(2, window.devicePixelRatio || 1);
    const ctx = canvas.getContext('2d');
    canvas.width = width * ratio;
    canvas.height = height * ratio;

    // The logo's own figure
    const figure = new Path2D('M-5.2 5.4C-5.2 2.4-2.9.6 0 .6C2.9.6 5.2 2.4 5.2 5.4C5.2 6.2 4.6 6.6 4 6.6H-4C-4.6 6.6-5.2 6.2-5.2 5.4Z');
    figure.arc(0, -3.3, 2.5, 0, 7);

    let seed = 11;
    const random = () => (seed = seed * 16807 % 2147483647) / 2147483647;

    // Depths into the hall, further on a narrow screen so everyone still fits
    const focal = height, room = height - top, span = width / focal;
    const deeper = Math.max(1, Math.sqrt(2 / span));
    const near = 180 * deeper, far = 520 * deeper, wall = 640 * deeper, signs = 430 * deeper;
    const signSize = Math.sqrt(deeper);
    const cameraHeight = .74 * room / (focal * (1 / near - 1 / far));
    const horizon = top + .27 * room - focal * cameraHeight / far;

    // Rows evenly spaced on the floor, so more people fit in the further ones
    const depths = Array.from({ length: 17 }, (_, row) => mix(near, far, row / 16));
    const allDepths = depths.reduce((a, b) => a + b);
    const people = [];
    for (let row = 16; row >= 0; row--) {
        const count = row ? Math.round(PEOPLE * depths[row] / allDepths) : PEOPLE - people.length;
        for (let i = 0; i < count; i++) {
            people.push({
                x: ((i + .5 + (random() - .5) * .7) / count - .5) * span * depths[row] * 1.12,
                depth: depths[row] + (random() - .5) * 15 * deeper,
                walk: random() < .3 ? (random() - .5) * 16 : 0,
                colour: random() < .14 ? CORAL : PAPER,
                light: .5 + random() * .45,
            });
        }
    }

    // The one the camera finds: near the middle, standing still
    const offTarget = (p) => Math.abs(p.x - span * near * .32) + Math.abs(p.depth - 330 * deeper);
    const one = people.reduce((best, p) => (offTarget(p) < offTarget(best) ? p : best));
    Object.assign(one, { walk: 0, colour: PAPER, light: .9 });
    people.sort((a, b) => (a === one ? 1 : b === one ? -1 : b.depth - a.depth)); // furthest first, and the one on top

    const startX = focal * one.x / one.depth, startY = horizon + focal * cameraHeight / one.depth;

    return (ms) => {
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
        ctx.clearRect(0, 0, width, height);
        if (ms >= FOUND) return;

        const k = clamp((ms - TERMINAL) / ZOOM);
        const e = k < .5 ? 2 * k * k : 1 - Math.pow(2 - 2 * k, 2) / 2;
        const appear = clamp(ms / 250), others = 1 - clamp((e - .66) / .3);
        const distance = zoomed(one.depth, focal / unit, e), up = zoomed(cameraHeight, 5, e);
        const eye = mix(startY, y, e) - focal * up / distance, across = one.x - startX * (1 - e) * distance / focal;

        // A place in the hall on the screen: [x, y, scale, distance], or null once behind the camera
        const at = (x, depth, high = 0) => {
            const away = depth - one.depth + distance;

            return away < 8 ? null : [width / 2 + focal * (x - across) / away, eye + focal * (up - high) / away, focal / away, away];
        };

        ctx.save();
        ctx.beginPath();
        ctx.rect(0, top, width, room);
        ctx.clip();

        if (others > 0) {
            ctx.globalAlpha = appear * others;

            // Windows along the back, with tails parked outside
            const wide = span * wall, a = at(-wide, wall, 112 * deeper), b = at(wide, wall, 6);
            const sky = ctx.createLinearGradient(0, a[1], 0, b[1]);
            sky.addColorStop(0, rgb(PAPER, .03));
            sky.addColorStop(1, rgb(PAPER, .15));
            ctx.fillStyle = sky;
            ctx.fillRect(a[0], a[1], b[0] - a[0], b[1] - a[1]);

            [-.36, -.1, .2, .43].forEach((place, i) => {
                ctx.fillStyle = i % 2 ? rgb(CORAL, .55) : rgb(PAPER, .4);
                ctx.beginPath();
                for (const [x, high] of [[-26, 6 / deeper], [-4, 72], [14, 72], [20, 6 / deeper]]) ctx.lineTo(...at(place * wide + x * deeper, wall, high * deeper).slice(0, 2));
                ctx.fill();
            });

            ctx.strokeStyle = rgb(NAVY);
            ctx.lineWidth = Math.max(1.5, 3 * a[2]);
            for (let x = -wide; x <= wide; x += 52 * deeper) {
                ctx.beginPath();
                ctx.moveTo(...at(x, wall, 112 * deeper).slice(0, 2));
                ctx.lineTo(...at(x, wall, 6).slice(0, 2));
                ctx.stroke();
            }

            [-.33, 0, .33].forEach((place, i) => {
                const sign = at(place * span * signs, signs, 66 * deeper);
                if (!sign) return;
                const [x, signY] = sign, size = sign[2] * signSize;
                ctx.fillStyle = '#18233B';
                ctx.beginPath();
                ctx.rect(x - 31 * size, signY - 10 * size, 62 * size, 20 * size);
                ctx.fill();
                ctx.fillStyle = rgb(CORAL);
                ctx.font = `700 ${12.5 * size}px 'Instrument Sans', system-ui, sans-serif`;
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText(`Gate ${i + 4}`, x, signY + size * .6);
            });
        }

        for (const p of people) {
            const place = at(p.x + p.walk * ms / 1000, p.depth);
            if (!place || place[0] < -90 || place[0] > width + 90) continue;

            // Solid colours dimmed towards the background, so people in front cover those behind
            const light = appear * (p === one ? mix(p.light, 1, clamp(e * 3)) : p.light * others);
            ctx.globalAlpha = p === one ? 1 : clamp((place[3] - 26) / 50) * clamp(others * 4);
            if (ctx.globalAlpha < .01) continue;
            ctx.fillStyle = rgb(p.colour.map((c, i) => mix(NAVY[i], c, light)));
            ctx.setTransform(ratio * place[2], 0, 0, ratio * place[2], ratio * place[0], ratio * place[1]);
            ctx.fill(figure);
        }

        ctx.restore();
        ctx.globalAlpha = 1;
    };
}

function play() {
    const canvas = document.createElement('canvas');
    canvas.className = 'intro-hall';
    canvas.setAttribute('aria-hidden', 'true');
    document.body.prepend(canvas);

    // The plane that draws the ring, in the mark's own 32 x 32 space
    const [topArc, bottomArc] = mark.querySelectorAll(':scope > path');
    const person = mark.querySelector('g');
    const plane = document.createElementNS('http://www.w3.org/2000/svg', 'g');
    plane.innerHTML = '<path transform="translate(28.6 16) rotate(180) scale(.46) translate(-12 -12)" d="M12 2c.8 0 1.4 1 1.4 2.4v5.9l8.6 4.6v2.2l-8.6-2.6-.3 5.4 2.6 1.9V23L12 22.1 8.3 23v-1.2l2.6-1.9-.3-5.4L2 17.1v-2.2l8.6-4.6V4.4C10.6 3 11.2 2 12 2z"/>';
    plane.style.cssText = 'transform-box: view-box; transform-origin: 16px 16px';
    mark.append(plane);
    for (const arc of [topArc, bottomArc]) {
        arc.setAttribute('pathLength', '100');
        arc.style.strokeDasharray = '100 200';
    }

    // Every movement is paused and set to the same moment, so they and the hall can't drift apart
    let time = 0, moves = [], drawHall;
    const move = (el, frames, delay, duration, easing = 'linear') => {
        const animation = el.animate(frames, { delay, duration, easing, fill: 'both' });
        animation.pause();
        moves.push(animation);
    };
    const show = () => {
        for (const animation of moves) animation.currentTime = time;
        drawHall(time);
    };
    const clear = () => {
        moves.forEach((animation) => animation.cancel());
        moves = [];
    };

    // Measure the page and set every movement up for it, at the moment it had reached
    const build = () => {
        clear();
        window.scrollTo(0, 0);

        const width = root.clientWidth, height = window.innerHeight;
        const top = document.querySelector('header.top').getBoundingClientRect().bottom, room = height - top;
        const box = lockup.getBoundingClientRect(), size = mark.getBoundingClientRect().width;

        // The logo as it is seen: without the space around the ring, and with the last letter's tight spacing given back
        const left = box.left + size / 16, right = box.right - (parseFloat(getComputedStyle(name).letterSpacing) || 0);
        const scale = Math.min(2.3, (width - 40) / (right - left)); // the whole logo, as wide as fits
        const unit = Math.min(room * .62, width * .6, 440) / 32; // the mark while it is alone, larger still
        const middle = box.left + box.width / 2;
        const x = width / 2 - middle - scale * ((left + right) / 2 - middle), y = top + room / 2 - (box.top + box.height / 2);
        const markX = (width / 2 - middle - x) / scale - (box.left + size / 2 - middle); // from its place in the logo to the centre

        drawHall = terminal(canvas, { width, height, top, unit: .9 * unit, y: top + room / 2 - .4 * unit });

        const hidden = { opacity: 0 }, shown = { opacity: 1 };
        move(person, [hidden, shown], FOUND - 1, 1); // takes over from the one in the hall

        const away = 'cubic-bezier(.45,.05,.8,.8)', home = 'cubic-bezier(.2,.2,.4,1)', turn = FOUND + 848;
        for (const [arc, start, easing] of [[topArc, FOUND, away], [bottomArc, turn, home]]) {
            move(arc, [{ strokeDashoffset: 100 }, { strokeDashoffset: 0 }], start, 752, easing);
            move(arc, [hidden, shown], start, 1);
        }
        move(plane, [
            { transform: 'rotate(203deg)', easing: away }, { transform: 'rotate(359deg)', offset: .47 },
            { transform: 'rotate(383deg)', offset: .53, easing: home }, { transform: 'rotate(536deg)' },
        ], FOUND, 1600);
        move(plane, [hidden, { opacity: 1, offset: .08 }, { opacity: 1, offset: .9 }, hidden], FOUND - 60, 1720);
        move(plane, [{ fill: rgb(PAPER) }, { fill: rgb(CORAL) }], FOUND + 752, 96);

        // The page's two glows come up with the arcs of their colour
        const [paleGlow, coralGlow] = document.querySelectorAll('.glow i');
        move(paleGlow, [hidden, shown], FOUND, 800);
        move(coralGlow, [hidden, shown], turn, 800);

        // The mark makes room, the name comes out from behind it, and the whole logo goes to its place
        move(mark, [{ transform: `translateX(${markX}px) scale(${unit * 32 / (size * scale)})` }, { transform: 'none' }], FOUND + 850, 650, 'cubic-bezier(.6,0,.2,1)');
        move(name, [{ opacity: 0, transform: 'translateX(-.45em)' }, { opacity: 1, transform: 'none' }], FOUND + 1020, 560, EASE_OUT);
        move(lockup, [{ transform: `translate(${x}px, ${y}px) scale(${scale})` }, { transform: 'none' }], DRAWN, 1000, 'cubic-bezier(.65,0,.15,1)');
        move(lockup, [shown, shown], 0, 1);

        // The page comes in around it from the top down
        [...hero.children].filter((el) => el !== lockup).forEach((el, i) => {
            move(el, [{ opacity: 0, transform: 'translateY(14px)' }, { opacity: 1, transform: 'none' }], DRAWN + 560 + i * 110, 610, EASE_OUT);
        });
        document.querySelectorAll('main > section, body > footer').forEach((el) => move(el, [hidden, shown], DRAWN + 890, 610, EASE_OUT));

        show();
    };

    // The page below is still unseen, so it holds at the top. Zooming the browser, turning a phone or a font arriving
    // late changes the measurements, and it carries on from where it was.
    const watching = new AbortController(), { signal } = watching;
    const hold = (e) => { if (!e.ctrlKey && !(e.touches?.length > 1) && e.cancelable) e.preventDefault(); };
    window.addEventListener('wheel', hold, { passive: false, signal });
    window.addEventListener('touchmove', hold, { passive: false, signal });
    window.addEventListener('scroll', () => window.scrollTo(0, 0), { signal });
    window.addEventListener('resize', build, { signal });
    const nameSize = new ResizeObserver(build);

    // Leaves the page exactly as it is without the opening
    const finish = () => {
        watching.abort();
        nameSize.disconnect();
        root.classList.remove('intro', 'intro-on');
        clear();
        canvas.remove();
        plane.remove();
        for (const arc of [topArc, bottomArc]) {
            arc.removeAttribute('pathLength');
            arc.removeAttribute('style');
        }
    };

    // A tab opened in the background waits, and plays when it is looked at
    let last = null;
    const step = (now) => {
        time += Math.min(100, now - (last ?? now));
        last = now;
        if (time >= TOTAL) return finish();
        show();
        requestAnimationFrame(step);
    };
    build();
    nameSize.observe(name);
    requestAnimationFrame(step);
}
