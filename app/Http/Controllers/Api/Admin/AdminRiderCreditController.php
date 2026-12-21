<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ride;
use App\Models\RiderCredit;
use App\Models\RiderPenalty;
use App\Models\User;
use App\Services\PlatformCreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The platform's half of cancellation fees: what came in, what the owner gave away, and the action
 * that turns part of it into a rider's credit. Money only moves through PlatformCreditService.
 */
class AdminRiderCreditController extends Controller
{
    public function __construct(private PlatformCreditService $credits) {}

    /** The log: collected, granted, remaining, plus the most recent fees and grants. */
    public function index(Request $request): JsonResponse
    {
        $fees = [];
        $penalties = RiderPenalty::orderByDesc('id')->limit(20)->get();
        $bookings = Ride::whereIn('id', $penalties->pluck('ride_id')->filter()->all())->pluck('booking_id', 'id')->all();
        foreach ($penalties as $p) {
            $feePiastres = (int) round(((float) $p->amount) * 100);
            $fees[] = [
                'id' => $p->id,
                'ride_id' => $p->ride_id,
                'booking_id' => $bookings[$p->ride_id] ?? null,
                'rider_id' => $p->rider_id,
                'fee' => round($feePiastres / 100, 2),
                // The captain takes the floored half; the platform's half takes the odd piastre.
                'driver_share' => round(intdiv($feePiastres, 2) / 100, 2),
                'platform_share' => round(($feePiastres - intdiv($feePiastres, 2)) / 100, 2),
                'settled_at' => $p->settled_at ? Carbon::parse($p->settled_at)->toIso8601String() : null,
                'created_at' => $p->created_at ? Carbon::parse($p->created_at)->toIso8601String() : null,
            ];
        }

        $grants = [];
        $rows = RiderCredit::orderByDesc('id')->limit(20)->get();
        $people = User::whereIn('id', $rows->pluck('user_id')->all())->get(['id', 'name', 'phone'])->keyBy('id');
        foreach ($rows as $c) {
            $person = $people->get($c->user_id);
            $grants[] = [
                'id' => $c->id,
                'user_id' => $c->user_id,
                'rider' => $person?->name,
                'phone' => $person?->phone,
                'amount' => (float) $c->amount,
                'source' => $c->source,
                'source_id' => $c->source_id,
                'note' => $c->note,
                'used_at' => $c->used_at ? Carbon::parse($c->used_at)->toIso8601String() : null,
                'created_at' => $c->created_at ? Carbon::parse($c->created_at)->toIso8601String() : null,
            ];
        }

        return response()->json(['success' => true, 'data' => [
            'pool' => $this->credits->poolSummary(),
            'rate' => $this->credits->rate(),
            'fees' => $fees,
            'grants' => $grants,
        ]]);
    }

    /**
     * Give a rider credit, either out of the cancellation-fee balance or as a plain gift.
     * The amount is in EGP; it is converted to piastres before anything is written.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => 'nullable|integer|exists:users,id',
            'phone' => 'nullable|string|max:20',
            'amount' => 'required|numeric|min:0.01|max:100000',
            'source' => 'nullable|in:cancellation_fee_gift,admin_gift',
            'ride_id' => 'nullable|integer|exists:rides,id',
            'note' => 'nullable|string|max:200',
        ]);

        $userId = $data['user_id'] ?? null;
        if (! $userId && ! empty($data['phone'])) {
            $userId = User::where('phone', $data['phone'])->value('id');
        }
        if (! $userId) {
            return response()->json(['success' => false, 'message' => 'Pick a rider (user_id or phone).'], 422);
        }

        $piastres = (int) round(((float) $data['amount']) * 100);
        $source = $data['source'] ?? PlatformCreditService::SOURCE_FEE;

        $result = $this->credits->grant(
            (int) $userId,
            $piastres,
            $source,
            $data['ride_id'] ?? null,
            $data['note'] ?? null,
            $request->user()->id,
        );

        if (! $result['ok']) {
            return response()->json(['success' => false, 'message' => $result['message']], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data' => [
                'credit' => $result['credit'],
                'pool' => $this->credits->poolSummary(),
            ],
        ], 201);
    }

    /** One rider's credit balance and where each part of it came from. */
    public function riderCredits(Request $request, int $userId): JsonResponse
    {
        $rows = [];
        foreach (RiderCredit::where('user_id', $userId)->orderByDesc('id')->get() as $c) {
            $rows[] = [
                'id' => $c->id, 'amount' => (float) $c->amount, 'source' => $c->source,
                'source_id' => $c->source_id, 'note' => $c->note,
                'used_at' => $c->used_at ? Carbon::parse($c->used_at)->toIso8601String() : null,
                'created_at' => $c->created_at ? Carbon::parse($c->created_at)->toIso8601String() : null,
            ];
        }

        return response()->json(['success' => true, 'data' => [
            'available' => RiderCredit::availablePiastres($userId) / 100,
            'rows' => $rows,
        ]]);
    }
}
