<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Airport;
use App\Services\FlightPlanner;
use App\Services\InternationalDestinationRouter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// GET /api/v1/plan-flight?dep=&arr=&aircraft=&max_nm=&limit=: the flights that would carry the most passengers
// waiting now (FlightPlanner), as the dashboard shows them, for the OzSystems bot's /flight.
// Only for whoever holds OZPAX_BOT_TOKEN, sent as a bearer token; with none set, it is not there at all.
class PlanFlightController extends Controller
{
    public function __invoke(Request $request, FlightPlanner $planner, InternationalDestinationRouter $router): JsonResponse
    {
        $token = (string) config('services.bot.token');
        abort_if($token === '', 404);
        abort_unless(is_string($request->bearerToken()) && hash_equals($token, $request->bearerToken()), 401);

        $input = $request->validate([
            'dep' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3,4}$/'],
            'arr' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3,4}$/'],
            'aircraft' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{2,4}$/'],
            'max_nm' => ['nullable', 'integer', 'min:50', 'max:10000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $dep = isset($input['dep']) ? strtoupper($input['dep']) : null;
        $arr = isset($input['arr']) ? strtoupper($input['arr']) : null;
        $aircraft = isset($input['aircraft']) ? strtoupper($input['aircraft']) : null;

        // An overseas airport flies as the nearest international destination, as on the dashboard
        $coords = Airport::whereIn('icao', array_filter([$dep, $arr]))->get(['icao', 'lat', 'lon'])
            ->mapWithKeys(fn (Airport $a) => [$a->icao => ['lat' => (float) $a->lat, 'lon' => (float) $a->lon]])->all();
        $reroutedDep = $router->reroute($dep, $coords);
        $reroutedArr = $router->reroute($arr, $coords);

        $plan = $planner->plan($reroutedDep, $reroutedArr, $aircraft, $input['max_nm'] ?? null, (int) ($input['limit'] ?? 4));

        return response()->json([
            'seats' => $plan['seats'],
            'aircraft' => $plan['aircraft'] ? ['icao' => $plan['aircraft']->icao_type, 'name' => $plan['aircraft']->name, 'max_pax' => $plan['aircraft']->max_pax] : null,
            'range_nm' => $plan['range_nm'],
            'too_far_nm' => $plan['too_far_nm'],
            'rerouted' => array_filter(['dep' => $reroutedDep !== $dep ? $reroutedDep : null, 'arr' => $reroutedArr !== $arr ? $reroutedArr : null]),
            'routes' => array_map(fn (array $route) => array_intersect_key($route, array_flip([
                'dep', 'arr', 'dep_name', 'arr_name', 'distance_nm', 'waiting', 'wanting', 'direct', 'connecting', 'estimate', 'flown_8w',
            ])), $plan['routes']),
            'plan_url' => route('dashboard', array_filter(['dep' => $dep, 'arr' => $arr, 'aircraft' => $aircraft, 'max_nm' => $input['max_nm'] ?? null])),
            'generated_at' => now()->toIso8601ZuluString(),
        ])->header('Cache-Control', 'no-store');
    }
}
