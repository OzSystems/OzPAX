<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PilotRoundup;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

// GET /api/v1/roundup?from=...&to=...: the figures behind the OzSystems bot's weekly pilot roundup
// (PilotRoundup). Only for whoever holds OZPAX_ROUNDUP_TOKEN, sent as a bearer token; with none set, it
// is not there at all.
class RoundupController extends Controller
{
    /** The longest period one request may ask for. */
    private const MAX_DAYS = 31;

    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('services.roundup.token');
        abort_if($token === '', 404);
        abort_unless(is_string($request->bearerToken()) && hash_equals($token, $request->bearerToken()), 401);

        try {
            $to = $request->filled('to') ? CarbonImmutable::parse((string) $request->query('to'))->utc() : CarbonImmutable::now('UTC');
            $from = $request->filled('from') ? CarbonImmutable::parse((string) $request->query('from'))->utc() : $to->subDays(7);
        } catch (Throwable) {
            return response()->json(['error' => 'from and to must be dates.'], 422);
        }

        if ($from->gte($to) || $from->diffInDays($to) > self::MAX_DAYS) {
            return response()->json(['error' => 'from must be before to, and at most '.self::MAX_DAYS.' days before it.'], 422);
        }

        return response()->json((new PilotRoundup($from, $to))->build());
    }
}
