<?php

namespace App\Providers;

use App\Models\User;
use App\Services\OzSystems\MemberProvider;
use App\Services\OzSystems\Members;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /** The OzSystems role that may open the monitoring pages and run their jobs. */
    public const DEVELOPER_ROLE = 'Developer';

    public const LEAD_DEVELOPER_ROLE = 'Lead Developer';

    /**
     * The OzPAX attribute (OzSystems, OzPAX group) that opens the passenger decision console. Held through a role in
     * OzSystems and checked by Gate::before like any attribute. Not "view console": attribute names are unique across
     * every site, and that one is OzServer's.
     */
    public const CONSOLE_ATTRIBUTE = 'view passenger console';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One copy of the accounts per request
        $this->app->scoped(Members::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Signed-in members are found in the copy of OzSystems' accounts, not a users table
        Auth::provider('ozsystems', fn () => new MemberProvider);

        // Any OzPAX attributes are given to roles in OzSystems. Anything not held is refused.
        Gate::before(fn (User $user, string $ability) => $user->holds($ability) ?: null);

        // The monitoring pages and the jobs they run by hand. Like an attribute, only trusted while the copy of
        // OzSystems' accounts is fresh, and never for a suspended account.
        // Lead Developers too, as in OzSystems, where they have everything.
        Gate::define('developer', fn (User $user) => $user->active
            && $user->hasAnyRole([self::DEVELOPER_ROLE, self::LEAD_DEVELOPER_ROLE])
            && ! app(Members::class)->isStale());

        // The admin buttons on My Stats that change passengers and airports for everyone (AdminController).
        Gate::define('lead-developer', fn (User $user) => $user->active
            && $user->hasAnyRole([self::LEAD_DEVELOPER_ROLE])
            && ! app(Members::class)->isStale());
    }
}
