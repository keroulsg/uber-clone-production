<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ride;
use App\Models\SavedPlace;
use App\Services\PlacesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlacesController extends Controller
{
    public function __construct(private PlacesService $places) {}

    /** Destination autocomplete: own saved places and recent destinations first, then address search. */
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => 'required|string|max:100',
            'lat' => 'nullable|numeric|between:-90,90', 'lng' => 'nullable|numeric|between:-180,180',
            'limit' => 'nullable|integer|min:1|max:15',
            // city = Cairo and Giza only (default). egypt = any Egyptian address, for intercity destinations.
            'scope' => 'nullable|in:city,egypt',
        ]);
        $q = trim($data['q']);
        if (mb_strlen($q) < config('places.min_query_length')) {
            return response()->json(['success' => true, 'data' => [], 'meta' => ['provider_error' => false]]);
        }
        $limit = (int) ($data['limit'] ?? config('places.max_results'));
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
        $uid = $request->user()->id;

        $saved = SavedPlace::where('user_id', $uid)->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('address', 'like', $like))
            ->limit(3)->get()->map(fn ($p) => [
                'id' => 'saved'.$p->id, 'name' => $p->name, 'address' => $p->address,
                'lat' => (float) $p->latitude, 'lng' => (float) $p->longitude, 'type' => $p->label, 'source' => 'saved',
            ]);
        $recent = Ride::where('rider_id', $uid)->where('destination_address', 'like', $like)->whereNotNull('destination_latitude')
            ->orderByDesc('id')->limit(30)->get(['destination_address', 'destination_latitude', 'destination_longitude'])
            ->unique('destination_address')->take(3)->map(fn ($r) => [
                'id' => 'recent'.md5($r->destination_address), 'name' => $r->destination_address, 'address' => '',
                'lat' => (float) $r->destination_latitude, 'lng' => (float) $r->destination_longitude, 'type' => null, 'source' => 'recent',
            ]);

        [$found, $failed] = $this->places->search(
            $q,
            isset($data['lat']) ? (float) $data['lat'] : null,
            isset($data['lng']) ? (float) $data['lng'] : null,
            $limit,
            ($data['scope'] ?? 'city') === 'egypt' ? $this->egyptBbox() : null,
        );

        $rows = $saved->concat($recent)->concat($found)->unique(fn ($r) => round($r['lat'], 4).':'.round($r['lng'], 4))->take($limit)->values();

        return response()->json(['success' => true, 'data' => $rows, 'meta' => ['provider_error' => $failed]]);
    }

    /** Egypt box in the provider's order: min_lon,min_lat,max_lon,max_lat (config keeps min_lat,max_lat,min_lng,max_lng). */
    private function egyptBbox(): string
    {
        [$minLat, $maxLat, $minLng, $maxLng] = config('intercity.bbox');

        return implode(',', [$minLng, $minLat, $maxLng, $maxLat]);
    }

    /** Turn a map pin (lat, lng) into an address for the pickup or destination field. */
    public function reverse(Request $request): JsonResponse
    {
        $data = $request->validate(['lat' => 'required|numeric|between:-90,90', 'lng' => 'required|numeric|between:-180,180']);
        $item = $this->places->reverse((float) $data['lat'], (float) $data['lng']);

        return response()->json(['success' => true, 'data' => $item ? $item + ['point' => ['lat' => (float) $data['lat'], 'lng' => (float) $data['lng']]] : null, 'meta' => ['provider_error' => $item === null]]);
    }
}
