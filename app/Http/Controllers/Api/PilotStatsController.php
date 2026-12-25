<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PilotSummary;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// GET /api/v1/pilot-stats?cid=: one pilot's month and year so far (PilotSummary), for the OzSystems bot's /stats,
// which only shows a member their own. Only for whoever holds OZPAX_BOT_TOKEN, sent as a bearer token; with none
// set, it is not there at all.
class PilotStatsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('services.bot.token');
        abort_if($token === '', 404);
        abort_unless(is_string($request->bearerToken()) && hash_equals($token, $request->bearerToken()), 401);

        $input = $request->validate(['cid' => ['required', 'integer', 'min:1', 'max:99999999']]);

        return response()->json((new PilotSummary((int) $input['cid'], CarbonImmutable::now('UTC')))->build());
    }
}
