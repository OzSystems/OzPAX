{{-- The footer on every page that has one. The version is in config/app.php, as the maps show it too (partials/map-nav). --}}
<footer>
    OzPax v{{ config('app.version') }} - an <a href="https://ozsystems.org" target="_blank">OzSystems</a> project<br>
    &copy; Joshua Micallef | {{ now()->year }}<br>
    <a href="{{ route('credits') }}">Credits</a>
</footer>