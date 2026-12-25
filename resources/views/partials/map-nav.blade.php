{{-- The bar across the top of every map page: home, the version, the four maps, and the account links. --}}
<nav id="map-nav" aria-label="Maps">
    <a class="brand glass" href="{{ route('welcome') }}" aria-label="OzPax home">
        @include('partials.brand-mark', ['on' => 'dark'])
        <span class="word">OzPax</span>
    </a>
    @if ($version = \App\Support\SiteVersion::current())
        <span class="version glass">v{{ $version }}</span>
    @endif
    <div class="links glass">
        @foreach (['live' => 'Live', 'past-flights' => 'All history', 'recent' => 'Last 8 weeks', 'heatmap' => 'Heatmap'] as $name => $label)
            <a href="{{ route($name) }}" data-view="{{ $name }}" @if (request()->routeIs($name)) class="active" aria-current="page" @endif>
                @if ($name === 'live')<span class="live-dot" aria-hidden="true"></span>@endif{{ $label }}
            </a>
        @endforeach
        <a href="{{ route('stats') }}">Stats</a>
    </div>
    <div class="account glass">
        @include('partials.account-links')
    </div>
</nav>
