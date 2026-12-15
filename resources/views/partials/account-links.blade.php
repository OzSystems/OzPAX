{{-- Log in, or My stats and Log out once signed in. Bare links: each page styles them as its nav does. --}}
@auth
    <a href="{{ route('my-stats') }}" @if (request()->routeIs('my-stats')) class="active" aria-current="page" @endif>My stats</a>
    <a href="{{ route('auth.logout') }}" title="Signed in as {{ auth()->user()->fullName('FLC') }}">Log out</a>
@else
    <a href="{{ route('auth.sso.login') }}">Log in</a>
@endauth
