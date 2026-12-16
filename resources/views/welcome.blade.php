<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>OzPax &mdash; Coming Late 2026</title>
        <meta name="description" content="OzPax is a passenger movement emulator for the VATSIM network, generating realistic individual passenger journeys from real network traffic.">
        @include('partials.brand-head')

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">

        <style>
            :root {
                --navy: #060A13;
                --navy-2: #0D1424;
                --paper: #EEF2FB;
                --text: #B9C2D6;
                --muted: #8590A8;
                --coral: #FF8A5B;
                --edge: rgba(238, 242, 251, 0.10);
                color-scheme: dark;
            }

            * {
                box-sizing: border-box;
            }

            body {
                margin: 0;
                min-height: 100vh;
                font-family: 'Instrument Sans', ui-sans-serif, system-ui, sans-serif;
                color: var(--text);
                background: var(--navy);
                display: flex;
                flex-direction: column;
                overflow-x: hidden;
                -webkit-font-smoothing: antialiased;
            }

            /* Two soft glows, the colours of the mark's two arcs */
            .glow {
                position: fixed;
                inset: 0;
                z-index: 0;
                pointer-events: none;
                background:
                    radial-gradient(ellipse 55% 45% at 50% 0%, rgba(238, 242, 251, 0.07), transparent 70%),
                    radial-gradient(ellipse 60% 50% at 50% 100%, rgba(255, 138, 91, 0.10), transparent 70%);
            }

            main {
                position: relative;
                z-index: 1;
                flex: 1;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                text-align: center;
                padding: 6rem 1.5rem 4rem;
            }

            .badge {
                display: inline-flex;
                align-items: center;
                gap: 0.5rem;
                padding: 0.4rem 0.9rem;
                border-radius: 999px;
                background: rgba(238, 242, 251, 0.05);
                border: 1px solid var(--edge);
                font-size: 0.8rem;
                font-weight: 600;
                letter-spacing: 0.04em;
                text-transform: uppercase;
                color: var(--paper);
                margin-bottom: 2.5rem;
            }

            .badge .dot {
                width: 8px;
                height: 8px;
                border-radius: 50%;
                background: var(--coral);
                box-shadow: 0 0 0 4px rgba(255, 138, 91, 0.22);
            }

            .lockup {
                display: inline-flex;
                align-items: center;
                gap: clamp(0.9rem, 2.2vw, 1.5rem);
                margin: 0 0 1.25rem;
            }

            .lockup .brand-mark {
                width: clamp(4rem, 9vw, 6rem);
                height: clamp(4rem, 9vw, 6rem);
            }

            h1 {
                font-size: clamp(3rem, 8vw, 5.5rem);
                line-height: 1;
                font-weight: 600;
                margin: 0;
                letter-spacing: -0.035em;
                color: var(--paper);
            }

            .tagline {
                font-size: clamp(1.05rem, 2vw, 1.35rem);
                font-weight: 500;
                color: var(--paper);
                max-width: 44rem;
                margin: 0.75rem 0 1.5rem;
            }

            .description {
                font-size: 1rem;
                line-height: 1.65;
                max-width: 38rem;
                margin: 0 0 3rem;
            }

            .features {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
                gap: 1.25rem;
                width: 100%;
                max-width: 60rem;
                margin-bottom: 3.5rem;
            }

            .feature {
                background: var(--navy-2);
                border: 1px solid var(--edge);
                border-radius: 1rem;
                padding: 1.5rem 1.25rem;
                text-align: left;
            }

            .feature .icon {
                width: 2.25rem;
                height: 2.25rem;
                border-radius: 0.65rem;
                background: rgba(255, 138, 91, 0.12);
                display: flex;
                align-items: center;
                justify-content: center;
                margin-bottom: 0.9rem;
            }

            .feature .icon svg {
                width: 1.2rem;
                height: 1.2rem;
                fill: var(--coral);
            }

            .feature h3 {
                font-size: 1rem;
                font-weight: 600;
                margin: 0 0 0.4rem;
                color: var(--paper);
            }

            .feature p {
                font-size: 0.875rem;
                line-height: 1.5;
                margin: 0;
            }

            .eta {
                display: flex;
                flex-direction: column;
                align-items: center;
                gap: 0.5rem;
            }

            .eta .label {
                font-size: 0.8rem;
                text-transform: uppercase;
                letter-spacing: 0.08em;
                color: var(--muted);
                font-weight: 600;
            }

            .eta .value {
                font-size: 1.75rem;
                font-weight: 600;
                color: var(--paper);
            }

            footer {
                position: relative;
                z-index: 1;
                text-align: center;
                padding: 1.5rem 1.5rem 2rem;
                font-size: 0.8rem;
                color: var(--muted);
            }

            footer a {
                color: var(--paper);
                text-decoration: none;
            }

            footer a:hover {
                color: var(--coral);
            }

            .account {
                position: fixed;
                top: 1rem;
                right: 1rem;
                z-index: 2;
                display: flex;
                gap: 0.25rem;
                padding: 0.3rem;
                border-radius: 999px;
                background: rgba(13, 20, 36, 0.8);
                border: 1px solid var(--edge);
                backdrop-filter: blur(6px);
                font-size: 0.85rem;
                font-weight: 600;
            }

            .account a {
                color: var(--paper);
                text-decoration: none;
                padding: 0.35rem 0.85rem;
                border-radius: 999px;
            }

            .account a:hover,
            .account a.active {
                background: rgba(238, 242, 251, 0.08);
            }

            :focus-visible {
                outline: 2px solid var(--coral);
                outline-offset: 3px;
                border-radius: 4px;
            }

            @media (max-width: 480px) {
                main { padding: 4.5rem 1.25rem 3rem; }
            }
        </style>
    </head>
    <body>
        @include('partials.flash')

        <nav class="account" aria-label="Account">
            @include('partials.account-links')
        </nav>

        <div class="glow" aria-hidden="true"></div>

        <main>
            <div class="badge"><span class="dot"></span> In Development</div>

            <div class="lockup">
                @include('partials.brand-mark', ['on' => 'dark'])
                <h1>OzPax</h1>
            </div>

            <p class="tagline">A passenger emulator for the VATSIM Network inside VATSIM Australia Pacific (VATPAC) Airspace.</p>

            <p class="description">
                OzPax watches network traffic in Australian and Oceania airspace and turns that
                traffic into a living population of individual passengers &mdash; each one
                planning a realistic journey, connecting through airports the network actually
                flies to, and boarding real pilots' aircraft to get where they need to go.
            </p>

            <div class="features">
                <div class="feature">
                    <div class="icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24"><path d="M12 2a5 5 0 0 1 5 5v3.5l4 2.5v2l-4-1v3l2 1.5V20l-4-1-4 1v-1.5l2-1.5v-3l-4 1v-2l4-2.5V7a5 5 0 0 1 5-5z"/></svg>
                    </div>
                    <h3>Individual passengers</h3>
                    <p>Every PAX is its own traveller with an origin, a destination, and a plan &mdash; not a generic statistic.</p>
                </div>
                <div class="feature">
                    <div class="icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 1 18 0 9 9 0 0 1-18 0zm9-7v7l5 3"/></svg>
                    </div>
                    <h3>Driven by real traffic</h3>
                    <p>Itineraries are built from flights previously flown on the network, so routings stay realistic to what occurs on VATSIM.</p>
                </div>
                <div class="feature">
                    <div class="icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24"><path d="M12 21s-7-5.6-7-11a7 7 0 0 1 14 0c0 5.4-7 11-7 11zm0-8a3 3 0 1 0 0-6 3 3 0 0 0 0 6z"/></svg>
                    </div>
                    <h3>Live network maps</h3>
                    <p>Watch passengers gather at airports and track live flights carrying them across the map.</p>
                </div>
            </div>

            <div class="eta">
                <span class="label">Expected Launch</span>
                <span class="value">Q4 '26 / Q1 '27</span>
            </div>

        </main>

        <footer>
            &copy; Joshua Micallef, {{ date('Y') }} <br>
            OzPax, an <a href="https://ozsystems.org">OzSystems</a> project <br>
            <a href="{{ route('credits') }}">Credits</a> <br>
        </footer>
    </body>
</html>
