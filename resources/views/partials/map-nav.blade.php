{{-- The bar across the top of every map page: home, the four maps, and the account links. --}}
<nav id="map-nav" aria-label="Maps">
    <a class="brand glass" href="{{ route('welcome') }}" aria-label="OzPAX home">
        <span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M22 16.5v-2l-8.5-5V4a1.5 1.5 0 0 0-3 0v5.5L2 14.5v2l8.5-2.6V19l-2.5 1.9V22l3.5-1 3.5 1v-1.1L12.5 19v-5.1z"/></svg></span>
        <span class="word">Oz<span>PAX</span></span>
    </a>
    <div class="links glass">
        @foreach (['live' => 'Live', 'past-flights' => 'All history', 'recent' => 'Last 8 weeks', 'heatmap' => 'Heatmap'] as $name => $label)
            <a href="{{ route($name) }}" @if (request()->routeIs($name)) class="active" aria-current="page" @endif>
                @if ($name === 'live')<span class="live-dot" aria-hidden="true"></span>@endif{{ $label }}
            </a>
        @endforeach
    </div>
    <div class="account glass">
        @include('partials.account-links')
    </div>
</nav>
