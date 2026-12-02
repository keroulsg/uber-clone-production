<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Referral;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReferralController extends Controller
{
    public function __construct(private ReferralService $referrals) {}

    public function me(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->referrals->stats($request->user())]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $rows = Referral::with('referrer:id,name,phone', 'referred:id,name,phone')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->latest('id')->limit(200)->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** Admin marks the reward as paid (paid outside the app). Only a qualified referral can be paid, once. */
    public function adminReward(int $id, Request $request): JsonResponse
    {
        $data = $request->validate(['reward_amount' => 'nullable|numeric|min:0']);

        $updated = DB::transaction(function () use ($id, $data, $request) {
            $ref = Referral::where('id', $id)->lockForUpdate()->first();
            if (! $ref) {
                return [404, 'Not found'];
            }
            if ($ref->status !== 'qualified') {
                return [409, "Referral is {$ref->status}, not qualified"];
            }
            $ref->update([
                'status' => 'rewarded',
                'reward_amount' => $data['reward_amount'] ?? config('referrals.reward_amount', 0),
                'rewarded_at' => now(),
                'rewarded_by' => $request->user()->id,
            ]);

            return [200, $ref->fresh()];
        });

        return $updated[0] === 200
            ? response()->json(['success' => true, 'data' => $updated[1]])
            : response()->json(['success' => false, 'message' => $updated[1]], $updated[0]);
    }
}
