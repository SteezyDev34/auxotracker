<?php

namespace App\Http\Controllers;

use App\Services\NbaPropsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class NbaPropsController extends Controller
{
    /** GET /api/matches/{eventId}/nba-props */
    public function show(int $eventId, NbaPropsService $service): JsonResponse
    {
        // Recalculé seulement quand de nouvelles stats ou absences sont arrivées.
        $version = DB::table('nba_player_games')->max('id') . '-' . DB::table('nba_absences')->where('event_id', $eventId)->value('updated_at');
        $props = Cache::remember("nba-props-{$eventId}-" . md5($version), 21600, fn () => $service->forEvent($eventId));

        return $props
            ? response()->json(['success' => true] + $props)
            : response()->json(['success' => false, 'message' => 'Match introuvable.'], 404);
    }
}
