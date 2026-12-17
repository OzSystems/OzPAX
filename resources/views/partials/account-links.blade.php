{{-- Log in, or My stats and Log out once signed in. Bare links: each page styles them as its nav does. --}}
@auth
    @can(\App\Support\Access::OPEN_CONSOLE)
        <a href="{{ route('console.index') }}" @if (request()->routeIs('console.*')) class="active" aria-current="page" @endif>Console</a>
    @endcan
    <a href="{{ route('my-stats') }}" @if (request()->routeIs('my-stats')) class="active" aria-current="page" @endif>My stats</a>
    <a href="{{ route('auth.logout') }}" title="Signed in as {{ auth()->user()->fullName('FLC') }}">Log out</a>
@else
    <a href="{{ route('auth.sso.login') }}">Log in</a>
@endauth
