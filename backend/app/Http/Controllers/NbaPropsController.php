<?php

namespace App\Http\Controllers;

use App\Services\NbaOddsRequests;
use App\Services\NbaPropsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class NbaPropsController extends Controller
{
    /** GET /api/matches/{eventId}/nba-props */
    public function show(int $eventId, NbaPropsService $service): JsonResponse
    {
        // Recalculé seulement quand de nouvelles stats ou absences sont arrivées.
        $version = DB::table('nba_player_games')->max('id') . '-' . DB::table('nba_absences')->where('event_id', $eventId)->value('updated_at')
            . '-' . DB::table('nba_prop_lines')->where('event_id', $eventId)->max('updated_at');
        $props = Cache::remember("nba-props-{$eventId}-" . md5($version), 21600, fn () => $service->forEvent($eventId));

        return $props
            ? response()->json(['success' => true] + $props)
            : response()->json(['success' => false, 'message' => 'Match introuvable.'], 404);
    }

    /** POST /api/matches/{eventId}/nba-odds : lire les cotes Stake maintenant (admin) */
    public function requestOdds(int $eventId, Request $request, NbaOddsRequests $requests): JsonResponse
    {
        // À l'ouverture, des cotes récentes suffisent ; le bouton les relit.
        return response()->json($requests->request($eventId, $request->boolean('force') ? 20 : 300));
    }

    /** GET /api/matches/{eventId}/nba-odds : où en est la lecture demandée */
    public function oddsStatus(int $eventId, NbaOddsRequests $requests): JsonResponse
    {
        return response()->json($requests->status($eventId));
    }

    /** GET /api/nba/picks?date=AAAA-MM-JJ */
    public function picks(Request $request, NbaPropsService $service): JsonResponse
    {
        $date = $request->validate(['date' => 'nullable|date_format:Y-m-d'])['date'] ?? now('Europe/Paris')->toDateString();

        return response()->json(['success' => true] + $service->picks($date));
    }
}
