<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SiteVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// POST /api/v1/version {title}: sets the site's version from a merged pull request's title (SiteVersion). Only for
// whoever holds VERSION_TOKEN, sent as a bearer token; with none set, it is not there at all.
class VersionController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('services.version.token');
        abort_if($token === '', 404);
        abort_unless(is_string($request->bearerToken()) && hash_equals($token, $request->bearerToken()), 401);

        $data = $request->validate(['title' => 'required|string|max:255']);

        return response()->json(['version' => SiteVersion::setFromTitle($data['title'])]);
    }
}
