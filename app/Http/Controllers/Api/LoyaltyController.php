<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverBonusAward;
use App\Models\LoyaltyPoint;
use App\Services\Loyalty\BonusService;
use App\Services\Loyalty\LoyaltyConfig;
use App\Services\Loyalty\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Loyalty status and bonus progress for the logged-in rider or captain. */
class LoyaltyController extends Controller
{
    public function __construct(private LoyaltyService $loyalty, private BonusService $bonuses) {}

    private function driver(Request $request): ?Driver
    {
        return Driver::where('user_id', $request->user()->id)->first();
    }

    public function rider(Request $request): JsonResponse
    {
        $s = $this->loyalty->riderStatus($request->user()->id);

        return response()->json(['success' => true, 'data' => [
            'tier' => $s['tier'], 'next_tier' => $s['next'], 'points_earned_12m' => $s['points'], 'points_balance' => $s['balance'],
            'points_to_next' => $s['to_next'], 'progress' => $s['progress'],
            'tiers' => LoyaltyConfig::get()['rider']['tiers'],
            'rank' => $this->loyalty->riderRank($request->user()->id),
            'ranks' => LoyaltyConfig::get()['rider']['ranks'] ?? [],
            'benefits_active' => LoyaltyConfig::programsEnabled(),
        ]]);
    }

    public function captain(Request $request): JsonResponse
    {
        $driver = $this->driver($request);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found', 'code' => 'NOT_FOUND'], 404);
        }
        $s = $this->loyalty->captainStatus($driver);

        return response()->json(['success' => true, 'data' => [
            'tier' => $s['tier'], 'next_tier' => $s['next'], 'trips_90d' => $s['trips'], 'rating' => $s['rating'], 'acceptance_rate' => $s['acceptance'],
            'progress' => $s['progress'], 'points_balance' => (int) LoyaltyPoint::where('user_id', $request->user()->id)->where('role', 'captain')->sum('points'),
            'tiers' => LoyaltyConfig::get()['captain']['tiers'], 'rank' => $this->loyalty->captainRank($driver),
            'ranks' => LoyaltyConfig::get()['captain']['ranks'] ?? [], 'benefits_active' => LoyaltyConfig::programsEnabled(),
        ]]);
    }

    public function history(Request $request): JsonResponse
    {
        $role = $this->driver($request) && $request->query('role') === 'captain' ? 'captain' : 'rider';
        $rows = LoyaltyPoint::where('user_id', $request->user()->id)->where('role', $role)->orderByDesc('id')->paginate(min(50, max(1, (int) $request->query('per_page', 20))));

        return response()->json(['success' => true, 'data' => $rows->items(), 'meta' => ['page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()]]);
    }

    public function bonusProgress(Request $request): JsonResponse
    {
        $driver = $this->driver($request);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found', 'code' => 'NOT_FOUND'], 404);
        }
        $items = $this->bonuses->progress($driver);
        $next = collect($items)->where('reached', false)->sortByDesc('percent')->first();

        return response()->json(['success' => true, 'data' => ['active' => LoyaltyConfig::programsEnabled(), 'rules' => $items, 'next' => $next]]);
    }

    public function bonusHistory(Request $request): JsonResponse
    {
        $driver = $this->driver($request);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found', 'code' => 'NOT_FOUND'], 404);
        }
        $rows = DriverBonusAward::with('rule:id,name,name_ar')->where('driver_id', $driver->id)->orderByDesc('id')->paginate(20);

        return response()->json(['success' => true, 'data' => $rows->getCollection()->map(fn ($a) => [
            'id' => $a->id, 'rule' => $a->rule?->name, 'rule_ar' => $a->rule?->name_ar, 'amount' => (float) $a->amount,
            'period' => $a->period_key, 'trips' => $a->trips_counted, 'awarded_at' => $a->created_at?->toIso8601String(),
        ])->values(), 'meta' => ['page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()]]);
    }
}
