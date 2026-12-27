<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Counts a visit to a page for the console (page_visits): at most once per browser per page per hour. The first
 * view sets an hour-long cookie for that page; views while it lasts aren't counted again. Only successful page loads
 * count (not a redirect to sign in), and obvious crawlers and link previews are skipped.
 *
 * Use as CountPageVisit::class.':live' - the argument is the page's key in PAGES.
 */
class CountPageVisit
{
    /** Page key => what the console calls it. */
    public const PAGES = [
        'live' => 'Live map',
        'history' => 'All history map',
        'recent' => 'Last 8 weeks map',
        'heatmap' => 'Heatmap',
        'dashboard' => 'Dashboard',
        'my-stats' => 'My stats',
        'plan-flight' => 'Plan a flight (now on the Dashboard)',
        'stats' => 'Network stats',
    ];

    private const COOKIE_MINUTES = 60;

    private const CRAWLER = '/bot|crawl|spider|slurp|preview|facebookexternalhit|embedly|discord|whatsapp|telegram|curl|wget|python|monitor/i';

    public function handle(Request $request, Closure $next, string $page): Response
    {
        $response = $next($request);

        $cookie = 'ozpax_seen_'.$page;

        if ($request->cookies->has($cookie)
            || ! $response->isSuccessful()
            || ! isset(self::PAGES[$page])
            || preg_match(self::CRAWLER, (string) $request->userAgent())
            || $request->headers->get('Purpose') === 'prefetch') {
            return $response;
        }

        // A count must never stop the page loading
        try {
            DB::table('page_visits')->upsert(
                [['page' => $page, 'hour' => now()->startOfHour(), 'visits' => 1]],
                ['page', 'hour'],
                ['visits' => DB::raw('visits + 1')]
            );
        } catch (Throwable $e) {
            report($e);

            return $response;
        }

        $response->headers->setCookie(cookie($cookie, '1', self::COOKIE_MINUTES));

        return $response;
    }
}
