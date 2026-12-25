<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>OzPax &mdash; Credits</title>
        <meta name="description" content="Third-party data sources, APIs, and services OzPax is built on.">
        @include('partials.brand-head', ['ogTitle' => 'OzPax - Credits'])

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
                background:
                    radial-gradient(ellipse 60% 40% at 50% 0%, rgba(238, 242, 251, 0.06), transparent 70%),
                    var(--navy);
                -webkit-font-smoothing: antialiased;
            }

            main {
                max-width: 44rem;
                margin: 0 auto;
                padding: 3rem 1.5rem 3rem;
            }

            .back {
                display: inline-flex;
                align-items: center;
                gap: 0.6rem;
                margin-bottom: 2.5rem;
                color: var(--paper);
                text-decoration: none;
                font-weight: 600;
                font-size: 1.05rem;
                letter-spacing: -0.01em;
            }

            .back .brand-mark {
                width: 1.9rem;
                height: 1.9rem;
            }

            .back:hover {
                color: var(--coral);
            }

            h1 {
                font-size: clamp(2rem, 5vw, 2.75rem);
                font-weight: 600;
                margin: 0 0 0.5rem;
                letter-spacing: -0.03em;
                color: var(--paper);
            }

            .intro {
                font-size: 1rem;
                line-height: 1.65;
                max-width: 38rem;
                margin: 0 0 2.5rem;
            }

            .credit {
                background: var(--navy-2);
                border: 1px solid var(--edge);
                border-radius: 1rem;
                padding: 1.25rem 1.5rem;
                margin-bottom: 1rem;
            }

            .credit h2 {
                font-size: 1.05rem;
                font-weight: 600;
                margin: 0 0 0.35rem;
                color: var(--paper);
            }

            .credit p {
                font-size: 0.9rem;
                line-height: 1.55;
                margin: 0 0 0.6rem;
            }

            .credit a.link {
                font-size: 0.85rem;
                font-weight: 600;
                color: var(--coral);
                text-decoration: none;
                word-break: break-all;
            }

            .credit a.link:hover {
                text-decoration: underline;
            }

            .category {
                font-size: 0.75rem;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.06em;
                color: var(--muted);
                margin: 2rem 0 0.75rem;
            }

            .category:first-of-type {
                margin-top: 0;
            }

            footer {
                text-align: center;
                padding: 1.5rem 1.5rem 2.5rem;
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

            :focus-visible {
                outline: 2px solid var(--coral);
                outline-offset: 3px;
                border-radius: 4px;
            }
        </style>
    </head>
    <body>
        <main>
            <a class="back" href="{{ route('welcome') }}" aria-label="Back to OzPax">@include('partials.brand-mark', ['on' => 'dark']) OzPax</a>

            <h1>Credits</h1>
            <p class="intro">
                OzPax is built entirely on top of real network data and a handful of
                third-party services and open datasets. None of these projects endorse
                or are affiliated with OzPax - they're credited here for transparency.
            </p>

            <div class="category">Network data</div>

            <div class="credit">
                <h2>VATSIM</h2>
                <p>The live pilot/flight data feed that everything in OzPax is derived from.</p>
                <a class="link" href="https://vatsim.net" target="_blank" rel="noopener">vatsim.net</a>
            </div>

            <div class="credit">
                <h2>VATSpy Data Project</h2>
                <p>Airport and FIR/sector boundary reference data, used to classify airports and draw the FIR overlay on the maps.</p>
                <a class="link" href="https://github.com/vatsimnetwork/vatspy-data-project" target="_blank" rel="noopener">github.com/vatsimnetwork/vatspy-data-project</a>
            </div>

            <div class="category">Maps</div>

            <div class="credit">
                <h2>Mapbox GL JS</h2>
                <p>Powers every map page - base map styling, rendering, and interaction.</p>
                <a class="link" href="https://www.mapbox.com/" target="_blank" rel="noopener">mapbox.com</a>
            </div>

            <div class="credit">
                <h2>OpenStreetMap</h2>
                <p>Underlying map data for the Mapbox base style.</p>
                <a class="link" href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">openstreetmap.org/copyright</a>
            </div>

            <div class="category">Reference data & APIs</div>

            <div class="credit">
                <h2>AirLabs</h2>
                <p>Airport runway elevation lookups, used to confirm landings/departures near the correct field.</p>
                <a class="link" href="https://airlabs.co/" target="_blank" rel="noopener">airlabs.co</a>
            </div>

            <div class="credit">
                <h2>AircraftEnginesDatabase (The CFR Project)</h2>
                <p>Certified maximum seat count per aircraft ICAO type, used to cap how many passengers a flight can carry.</p>
                <a class="link" href="https://github.com/The-CFR-Project/AircraftEnginesDatabase" target="_blank" rel="noopener">github.com/The-CFR-Project/AircraftEnginesDatabase</a>
            </div>

            <div class="credit">
                <h2>Random User Generator</h2>
                <p>Generates the pool of passenger names used across OzPax's simulated population.</p>
                <a class="link" href="https://randomuser.me/" target="_blank" rel="noopener">randomuser.me</a>
            </div>

            <div class="category">Built with</div>

            <div class="credit">
                <h2>Laravel</h2>
                <p>The web framework OzPax runs on.</p>
                <a class="link" href="https://laravel.com/" target="_blank" rel="noopener">laravel.com</a>
            </div>
        </main>

        <footer>
            &copy; Joshua Micallef, {{ date('Y') }} <br>
            OzPax{{ ($version = \App\Support\SiteVersion::current()) ? " v{$version}" : '' }}, an <a href="https://ozsystems.org">OzSystems</a> project <br>
            <a href="{{ route('credits') }}">Credits</a> <br>
        </footer>
    </body>
</html>
