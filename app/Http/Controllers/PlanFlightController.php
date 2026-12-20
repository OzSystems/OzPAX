<?php

namespace App\Http\Controllers;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Services\FlightPlanner;
use App\Services\InternationalDestinationRouter;
use Illuminate\Http\Request;
use Illuminate\View\View;

// /plan-flight: suggests the flights that would carry the most of the passengers waiting now (FlightPlanner).
class PlanFlightController extends Controller
{
    public function index(Request $request, FlightPlanner $planner, InternationalDestinationRouter $router): View
    {
        $input = $request->validate([
            'dep' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3,4}$/'],
            'arr' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3,4}$/'],
            'aircraft' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{2,4}$/'],
            'max_nm' => ['nullable', 'integer', 'min:50', 'max:10000'],
        ]);

        $dep = isset($input['dep']) ? strtoupper($input['dep']) : null;
        $arr = isset($input['arr']) ? strtoupper($input['arr']) : null;
        $aircraft = isset($input['aircraft']) ? strtoupper($input['aircraft']) : null;

        // An overseas airport flies as the nearest international destination, as a real flight plan would
        $coords = Airport::whereIn('icao', array_filter([$dep, $arr]))->get(['icao', 'lat', 'lon'])
            ->mapWithKeys(fn (Airport $a) => [$a->icao => ['lat' => (float) $a->lat, 'lon' => (float) $a->lon]])->all();
        $reroutedDep = $router->reroute($dep, $coords);
        $reroutedArr = $router->reroute($arr, $coords);

        $submitted = $request->hasAny(['dep', 'arr', 'aircraft', 'max_nm']);

        return view('plan-flight', [
            'input' => ['dep' => $dep, 'arr' => $arr, 'aircraft' => $aircraft, 'max_nm' => $input['max_nm'] ?? null],
            'rerouted' => array_filter(['dep' => $reroutedDep !== $dep ? $reroutedDep : null, 'arr' => $reroutedArr !== $arr ? $reroutedArr : null]),
            'plan' => $submitted ? $planner->plan($reroutedDep, $reroutedArr, $aircraft, $input['max_nm'] ?? null) : null,
            'aircraftTypes' => AircraftType::orderBy('icao_type')->get(['icao_type', 'name', 'max_pax']),
        ]);
    }
}
