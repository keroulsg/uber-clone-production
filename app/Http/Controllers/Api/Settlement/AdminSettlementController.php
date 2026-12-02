<?php

namespace App\Http\Controllers\Api\Settlement;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverDebt;
use App\Models\DriverSettlement;
use App\Services\AuditLogService;
use App\Services\DriverDebtService;
use App\Services\LedgerPostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminSettlementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DriverSettlement::with('driver.user');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $settlements = $query->latest()->paginate(20);

        return response()->json([
            'success' => true,
            'data' => [
                'data' => $settlements->items(),
                'meta' => [
                    'currentPage' => $settlements->currentPage(),
                    'lastPage' => $settlements->lastPage(),
                    'perPage' => $settlements->perPage(),
                    'total' => $settlements->total(),
                    'from' => $settlements->firstItem() ?? 0,
                    'to' => $settlements->lastItem() ?? 0,
                ],
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $settlement = DriverSettlement::with('driver.user', 'reviewer')->find($id);
        if (! $settlement) {
            return response()->json(['success' => false, 'message' => 'Settlement not found'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $settlement,
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id) {
            $settlement = DriverSettlement::where('id', $id)->lockForUpdate()->first();
            if (! $settlement) {
                return response()->json(['success' => false, 'message' => 'Settlement not found'], 404);
            }

            if ($settlement->status !== 'pending') {
                return response()->json(['success' => false, 'message' => 'Only pending settlements can be approved'], 422);
            }

            $unpaidDebts = DriverDebt::where('driver_id', $settlement->driver_id)
                ->whereNull('paid_at')
                ->orderBy('created_at')
                ->lockForUpdate()
                ->get();

            $remaining = round((float) $settlement->amount, 2);

            foreach ($unpaidDebts as $debt) {
                if ($remaining <= 0) {
                    break;
                }

                $debtAmount = round((float) $debt->amount, 2);
                if ($debtAmount <= $remaining) {
                    $debt->update(['paid_at' => now()]);
                    $remaining = round($remaining - $debtAmount, 2);
                } else {
                    // Partial payment: split the debt into a paid part and the unpaid rest
                    DriverDebt::create([
                        'driver_id' => $debt->driver_id,
                        'ride_id' => $debt->ride_id,
                        'type' => $debt->type,
                        'amount' => $remaining,
                        'paid_at' => now(),
                    ]);
                    $debt->update(['amount' => round($debtAmount - $remaining, 2)]);
                    $remaining = 0;
                }
            }

            $driverUserId = Driver::where('id', $settlement->driver_id)->value('user_id') ?? 0;
            $amt = number_format((float) $settlement->amount, 2, '.', '');
            app(LedgerPostingService::class)->post("settlement-{$settlement->id}", "Captain commission settlement #{$settlement->id}", [
                ['account' => 'platform_instapay', 'type' => 'asset', 'debit' => $amt],
                ['account' => "cash_held_by_driver:{$driverUserId}", 'type' => 'asset', 'credit' => $amt, 'user_id' => $driverUserId ?: null],
            ], 'settlement', $settlement->id);

            $settlement->update([
                'status' => 'approved',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            $driver = Driver::find($settlement->driver_id);
            if ($driver) {
                app(DriverDebtService::class)->refreshDriverState($driver);
            }

            AuditLogService::log(
                'settlement_approved',
                $request->user()->id,
                'admin',
                DriverSettlement::class,
                $settlement->id,
                (float) $settlement->amount,
                ['driver_id' => $settlement->driver_id]
            );

            return response()->json([
                'success' => true,
                'message' => 'Settlement approved. Debts marked as paid.',
            ]);
        });
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'rejection_reason' => 'required|string|max:1000',
        ]);

        return DB::transaction(function () use ($request, $id) {
            $settlement = DriverSettlement::where('id', $id)->lockForUpdate()->first();
            if (! $settlement) {
                return response()->json(['success' => false, 'message' => 'Settlement not found'], 404);
            }

            if ($settlement->status !== 'pending') {
                return response()->json(['success' => false, 'message' => 'Only pending settlements can be rejected'], 422);
            }

            $settlement->update([
                'status' => 'rejected',
                'rejection_reason' => $request->input('rejection_reason'),
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            AuditLogService::log(
                'settlement_rejected',
                $request->user()->id,
                'admin',
                DriverSettlement::class,
                $settlement->id,
                (float) $settlement->amount,
                ['driver_id' => $settlement->driver_id, 'reason' => $request->input('rejection_reason')]
            );

            return response()->json([
                'success' => true,
                'message' => 'Settlement rejected. Debt remains unpaid.',
            ]);
        });
    }

    public function driverSettlements(int $driverId): JsonResponse
    {
        $settlements = DriverSettlement::where('driver_id', $driverId)
            ->with('reviewer')
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data' => $settlements,
        ]);
    }
}
