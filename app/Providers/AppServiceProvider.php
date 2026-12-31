<?php

namespace App\Providers;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\OzSystems\MemberProvider;
use App\Services\OzSystems\Members;
use App\Services\VatsimFeed;
use App\Support\Access;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /** The OzSystems role that holds every OzPAX attribute, as it has everything in OzSystems. */
    public const LEAD_DEVELOPER_ROLE = 'Lead Developer';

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
        // /up, which the status page checks each minute, also fails when the database does
        Event::listen(DiagnosingHealth::class, function () {
            DB::select('select 1');
        });
        Event::listen(RequestHandled::class, function (RequestHandled $event) {
            if ($event->request->is('up') && $event->response->isOk() && ($problem = VatsimFeed::problem()) !== null) {
                $event->response->headers->set('X-OzSystems-Degraded', $problem);
            }
        });

        // Signed-in members are found in the copy of OzSystems' accounts, not a users table
        Auth::provider('ozsystems', fn () => new MemberProvider);

        // The OzPAX attributes (App\Support\Access) are given to roles in OzSystems. A Lead Developer holds them all,
        // so a missed grant can't lock out the people who fix it. Like an attribute, that's only trusted while the
        // copy of OzSystems' accounts is fresh, and never for a suspended account. Anything not held is refused.
        Gate::before(function (User $user, string $ability) {
            if ($user->active && $user->hasAnyRole([self::LEAD_DEVELOPER_ROLE]) && ! app(Members::class)->isStale()) {
                return true;
            }

            return $user->holds($ability) ?: null;
        });

        // Any console attribute opens the console: its home and the Console link. Each page then asks for its own.
        Gate::define(Access::OPEN_CONSOLE, fn (User $user) => collect(Access::CONSOLE_ATTRIBUTES)->contains(fn ($a) => $user->holds($a)));

        // A job that threw, on the console's activity page
        Event::listen(JobFailed::class, fn (JobFailed $event) => ActivityLog::record(
            class_basename($event->job->resolveName()),
            'Failed: '.$event->exception->getMessage(),
            ['exception' => get_class($event->exception), 'at' => $event->exception->getFile().':'.$event->exception->getLine()],
            'error'
        ));
    }
}
