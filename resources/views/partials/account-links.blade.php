{{-- Log in, or the pilot's name opening their menu once signed in. The menu looks the same on every page. --}}
@auth
    @can(\App\Support\Access::OPEN_CONSOLE)
        <a href="{{ route('console.index') }}" @if (request()->routeIs('console.*')) class="active" aria-current="page" @endif>Console</a>
    @endcan
    <details class="account-menu">
        <summary @if (request()->routeIs(array_keys(\App\Http\Controllers\DashboardController::PAGES))) class="active" @endif>
            {{ auth()->user()->fullName('FL') ?? 'CID '.auth()->id() }}
        </summary>
        <div class="account-menu-list">
            @foreach (\App\Http\Controllers\DashboardController::PAGES as $route => $label)
                <a href="{{ route($route) }}" @if (request()->routeIs($route)) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
            <hr>
            <a href="{{ config('ozsystems.url') }}/profile">OzSystems Profile</a>
            <a href="{{ route('auth.logout') }}">Log out</a>
        </div>
    </details>
    @once
        <style>
            .account-menu { position: relative; }
            .account-menu > summary { list-style: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 999px; color: #C7CEDD; white-space: nowrap; font: inherit; }
            .account-menu > summary::-webkit-details-marker { display: none; }
            .account-menu > summary::after { content: ''; width: 6px; height: 6px; border: solid currentColor; border-width: 0 1.5px 1.5px 0; transform: translateY(-2px) rotate(45deg); }
            .account-menu > summary:hover, .account-menu[open] > summary, .account-menu > summary.active { background: rgba(238, 242, 251, .1); color: #EEF2FB; }
            .account-menu-list { position: absolute; right: 0; top: calc(100% + 8px); z-index: 50; min-width: 190px; padding: 6px; display: grid; gap: 2px; background: #0D1424; border: 1px solid rgba(238, 242, 251, .14); border-radius: 12px; box-shadow: 0 12px 32px rgba(0, 0, 0, .35); }
            .account-menu .account-menu-list a { display: block; padding: 8px 12px; border-radius: 8px; color: #C7CEDD; text-decoration: none; font-size: 14px; font-weight: 600; white-space: nowrap; background: none; }
            .account-menu .account-menu-list a:hover, .account-menu .account-menu-list a[aria-current] { background: rgba(238, 242, 251, .08); color: #EEF2FB; }
            .account-menu-list hr { margin: 4px 6px; border: 0; border-top: 1px solid rgba(238, 242, 251, .12); }
        </style>
        <script>
            // Close the account menu on a click outside it, or Escape
            document.addEventListener('click', (e) => document.querySelectorAll('details.account-menu[open]').forEach((d) => d.contains(e.target) || d.removeAttribute('open')));
            document.addEventListener('keydown', (e) => e.key === 'Escape' && document.querySelectorAll('details.account-menu[open]').forEach((d) => d.removeAttribute('open')));
        </script>
    @endonce
@else
    <a href="{{ route('auth.sso.login') }}">Log in</a>
@endauth
