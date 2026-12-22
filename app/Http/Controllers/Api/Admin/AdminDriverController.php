<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\PaymentStatus;
use App\Enums\RideStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\DriverResource;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\RideResource;
use App\Models\BanHistory;
use App\Models\Driver;
use App\Models\DriverDebt;
use App\Models\DriverPenalty;
use App\Models\DriverWarning;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Ride;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminDriverController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Driver::with('user', 'vehicles.vehicleType', 'debts')->latest();

        $status = (string) $request->input('status', '');
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($request->filled('is_online')) {
            $query->where('is_online', $request->boolean('is_online'));
        }

        switch ((string) $request->input('women_mode', '')) {
            case 'approved':
                $query->where('female_only', true)->whereNotNull('women_mode_approved_at');
                break;
            case 'not_approved':
                $query->where(function ($q) {
                    $q->where('female_only', false)->orWhereNull('women_mode_approved_at');
                });
                break;
            case 'child_seat':
                $query->where('has_child_seat', true);
                break;
        }

        switch ((string) $request->input('verification', '')) {
            case 'pending':
                $query->where('verification_document->status', 'pending_review');
                break;
            case 'approved':
                $query->where('verification_document->status', 'approved');
                break;
            case 'rejected':
                $query->where('verification_document->status', 'rejected');
                break;
            case 'none':
                $query->whereNull('verification_document');
                break;
        }

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', function ($u) use ($search) {
                    $u->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                })->orWhere('license_number', 'like', "%{$search}%");
            });
        }

        $paginator = $query->paginate(min(50, max(1, $request->integer('per_page', 20))));
        $drivers = $paginator->items();
        $now = now();

        $driverData = array_map(fn ($d) => [
            'driver' => new DriverResource($d),
            'outstanding_debt' => (float) $d->debts->whereNull('paid_at')->sum('amount'),
            'unpaid_commission' => (float) $d->debts->whereNull('paid_at')->where('type', 'commission')->sum('amount'),
            'cash_change_liability' => (float) $d->debts->whereNull('paid_at')->where('type', 'cash_change_liability')->sum('amount'),
            'total_rides' => (int) Ride::where('driver_id', $d->id)->count(),
            'completed_rides' => (int) Ride::where('driver_id', $d->id)->where('status', RideStatus::RideCompleted)->count(),
            'today_completed_rides' => (int) Ride::where('driver_id', $d->id)->where('status', RideStatus::RideCompleted)->whereDate('completed_at', $now->toDateString())->count(),
            'today_earnings' => (float) Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $d->id))->where('status', PaymentStatus::Completed)->whereDate('paid_at', $now->toDateString())->sum('driver_amount'),
            'total_earnings' => (float) Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $d->id))->where('status', PaymentStatus::Completed)->sum('driver_amount'),
            'cash_collected' => (float) Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $d->id))->where('status', PaymentStatus::Completed)->where('payment_method', 'cash')->sum('amount'),
            'wallet_earnings' => (float) Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $d->id))->where('status', PaymentStatus::Completed)->where('payment_method', 'wallet')->sum('driver_amount'),
            // Read only: when his weekly settlement is due and whether he is late. Nothing is charged here.
            'settlement' => app(\App\Services\SettlementSchedule::class)->statusFromAmount(
                (float) $d->debts->whereNull('paid_at')->sum('amount'),
                $now
            ),
        ], $drivers);

        return response()->json([
            'success' => true,
            'data' => [
                'data' => $driverData,
                'meta' => [
                    'currentPage' => $paginator->currentPage(),
                    'lastPage' => $paginator->lastPage(),
                    'perPage' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'from' => $paginator->firstItem() ?? 0,
                    'to' => $paginator->lastItem() ?? 0,
                    'pending_verification' => Driver::where('verification_document->status', 'pending_review')->count(),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'license_number' => 'nullable|string',
        ]);

        $driver = Driver::create($request->only(['user_id', 'license_number']));

        return response()->json([
            'success' => true,
            'message' => 'Driver created',
            'data' => new DriverResource($driver->load('user')),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $driver = Driver::with('user', 'vehicles.vehicleType', 'warnings', 'penalties')->find($id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $now = now();
        $allCompletedPayments = Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $id))
            ->where('status', PaymentStatus::Completed);

        $totalEarnings = (float) (clone $allCompletedPayments)->sum('driver_amount');
        $todayEarnings = (float) (clone $allCompletedPayments)->whereDate('paid_at', $now->toDateString())->sum('driver_amount');
        $weekEarnings = (float) (clone $allCompletedPayments)->whereBetween('paid_at', [$now->startOfWeek()->toDateString(), $now->endOfWeek()->toDateString()])->sum('driver_amount');
        $monthEarnings = (float) (clone $allCompletedPayments)->whereMonth('paid_at', $now->month)->whereYear('paid_at', $now->year)->sum('driver_amount');
        $totalCashCollected = (float) (clone $allCompletedPayments)->where('payment_method', 'cash')->sum('amount');
        $walletRevenue = (float) (clone $allCompletedPayments)->where('payment_method', 'wallet')->sum('driver_amount');
        $cashRidesCount = (int) (clone $allCompletedPayments)->where('payment_method', 'cash')->count();
        $walletRidesCount = (int) (clone $allCompletedPayments)->where('payment_method', 'wallet')->count();

        $rides = Ride::where('driver_id', $id)->get();
        $completedRides = $rides->filter(fn ($r) => $r->status === RideStatus::RideCompleted)->count();
        $todayCompletedRides = Ride::where('driver_id', $id)->where('status', RideStatus::RideCompleted)->whereDate('completed_at', $now->toDateString())->count();
        $cancelledRides = $rides->filter(fn ($r) => in_array($r->status, [
            RideStatus::Cancelled,
            RideStatus::CancelledByRider,
            RideStatus::CancelledByDriver,
        ], true))->count();

        $unpaidDebts = $driver->debts()->whereNull('paid_at');
        $totalDebt = (float) (clone $unpaidDebts)->sum('amount');
        $unpaidCommission = (float) (clone $unpaidDebts)->where('type', 'commission')->sum('amount');
        $cashChangeLiability = (float) (clone $unpaidDebts)->where('type', 'cash_change_liability')->sum('amount');
        $todayCommissionDue = (float) (clone $unpaidDebts)->where('type', 'commission')->whereDate('created_at', $now->toDateString())->sum('amount');
        $weekCommissionDue = (float) (clone $unpaidDebts)->where('type', 'commission')->whereBetween('created_at', [$now->startOfWeek()->toDateString(), $now->endOfWeek()->toDateString()])->sum('amount');
        $lastDebtAt = $unpaidDebts->latest()->first()?->created_at?->toISOString();

        $recentFinanceRows = Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $id))
            ->with('ride')
            ->where('status', PaymentStatus::Completed)
            ->latest()
            ->take(10)
            ->get()
            ->map(fn ($p) => [
                'payment_id' => (string) $p->id,
                'booking_id' => $p->ride?->booking_id ?? 'RIDE-'.str_pad((string) $p->ride_id, 6, '0', STR_PAD_LEFT),
                'date' => $p->paid_at?->toISOString(),
                'payment_method' => $p->payment_method,
                'total_fare' => (float) $p->amount,
                'commission' => (float) $p->company_commission,
                'driver_payout' => (float) $p->driver_amount,
                'has_debt' => DriverDebt::where('ride_id', $p->ride_id)->where('driver_id', $id)->exists(),
                'debt_status' => DriverDebt::where('ride_id', $p->ride_id)->where('driver_id', $id)->value('paid_at') ? 'paid' : 'unpaid',
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'driver' => new DriverResource($driver),
                'performance' => [
                    'total_rides' => $rides->count(),
                    'completed_rides' => $completedRides,
                    'today_completed_rides' => $todayCompletedRides,
                    'cancelled_rides' => $cancelledRides,
                    'completion_rate' => $rides->count() > 0 ? round(($completedRides / $rides->count()) * 100, 1) : 0,
                    'average_rating' => (float) $driver->average_rating,
                    'total_earnings' => $totalEarnings,
                    'today_earnings' => $todayEarnings,
                    'weekly_earnings' => $weekEarnings,
                    'monthly_earnings' => $monthEarnings,
                    'total_cash_collected' => $totalCashCollected,
                    'wallet_revenue' => $walletRevenue,
                    'cash_rides_count' => $cashRidesCount,
                    'wallet_rides_count' => $walletRidesCount,
                ],
                'company_dues' => [
                    'total_debt' => $totalDebt,
                    'unpaid_commission' => $unpaidCommission,
                    'cash_change_liability' => $cashChangeLiability,
                    'today_commission_due' => $todayCommissionDue,
                    'weekly_commission_due' => $weekCommissionDue,
                    'last_debt_created_at' => $lastDebtAt,
                ],
                'recent_finance_rows' => $recentFinanceRows,
                'warnings' => $driver->warnings ?? [],
                'penalties' => $driver->penalties ?? [],
                'recent_rides' => RideResource::collection(
                    Ride::where('driver_id', $id)
                        ->with('rider', 'driver.user', 'vehicle', 'vehicleType', 'payment')
                        ->latest()
                        ->take(5)
                        ->get()
                ),
            ],
        ]);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        $driver = Driver::find($id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $driver->update($request->only([
            'license_number', 'address', 'city', 'state',
            'is_active', 'is_approved', 'is_verified',
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Driver updated',
        ]);
    }

    public function approve(int $id, Request $request): JsonResponse
    {
        $driver = Driver::find($id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $driver->update([
            'is_approved' => true,
            'is_verified' => true,
            'status' => 'approved',
            'is_active' => true,
            'verification_document' => $this->reviewedDocuments($driver->documentReview(), 'approved', $request->user()->id, null),
        ]);

        AuditLogService::log(
            'document_approved',
            $request->user()->id,
            'admin',
            Driver::class,
            $driver->id,
            null,
            ['action' => 'driver_approved']
        );

        $this->notifyCaptain($driver->user_id, 'driver_verification_approved', [
            'title' => 'Documents approved',
            'message' => 'Your documents were approved. You can go online and start receiving rides.',
            'driver_id' => $driver->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Driver approved',
            'data' => new DriverResource($driver->fresh()),
        ]);
    }

    public function reject(int $id, Request $request): JsonResponse
    {
        $driver = Driver::find($id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|min:3|max:500',
        ]);
        $reason = isset($validated['reason']) ? trim($validated['reason']) : null;

        $driver->update([
            'is_approved' => false,
            'status' => 'rejected',
            'verification_document' => $this->reviewedDocuments($driver->documentReview(), 'rejected', $request->user()->id, $reason),
        ]);

        AuditLogService::log(
            'document_rejected',
            $request->user()->id,
            'admin',
            Driver::class,
            $driver->id,
            null,
            ['action' => 'driver_rejected', 'reason' => $reason]
        );

        $this->notifyCaptain($driver->user_id, 'driver_verification_rejected', [
            'title' => 'Documents need another look',
            'message' => $reason
                ? 'Your documents were rejected: '.$reason.' Upload new photos and send them again.'
                : 'Your documents were rejected. Upload new photos and send them again.',
            'driver_id' => $driver->id,
            'reason' => $reason,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Driver rejected',
            'data' => new DriverResource($driver->fresh()),
        ]);
    }

    /** Keep the uploaded set's review history together with the decision. */
    private function reviewedDocuments(mixed $current, string $status, int $adminId, ?string $reason): array
    {
        return array_merge(is_array($current) ? $current : [], [
            'status' => $status,
            'reviewed_at' => now()->toIso8601String(),
            'reviewed_by' => $adminId,
            'rejection_reason' => $reason,
        ]);
    }

    /** Tell the captain the outcome in the app and on their phone (the Notification model pushes). */
    private function notifyCaptain(?int $userId, string $type, array $data): void
    {
        if (! $userId) {
            return;
        }

        Notification::create([
            'type' => $type,
            'notifiable_type' => User::class,
            'notifiable_id' => $userId,
            'data' => $data,
        ]);
    }

    /**
     * Women's mode is granted by an admin, never by the captain. She is a female captain whose
     * documents were checked; the child-seat flag is recorded at the same time.
     */
    public function womenMode(int $id, Request $request): JsonResponse
    {
        $driver = Driver::find($id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $validated = $request->validate([
            'approved' => 'required|boolean',
            'has_child_seat' => 'nullable|boolean',
            'child_seat_type' => 'nullable|in:seat,booster',
        ]);

        $approved = (bool) $validated['approved'];

        $driver->update([
            'female_only' => $approved,
            'women_mode_approved_at' => $approved ? now() : null,
            'women_mode_approved_by' => $approved ? $request->user()->id : null,
            'has_child_seat' => array_key_exists('has_child_seat', $validated) ? (bool) $validated['has_child_seat'] : $driver->has_child_seat,
            'child_seat_type' => $validated['child_seat_type'] ?? $driver->child_seat_type,
        ]);

        AuditLogService::log(
            'women_mode_updated',
            $request->user()->id,
            'admin',
            Driver::class,
            $driver->id,
            null,
            ['approved' => $approved, 'has_child_seat' => (bool) $driver->has_child_seat],
        );

        $this->notifyCaptain($driver->user_id, $approved ? 'women_mode_approved' : 'women_mode_removed', [
            'title' => $approved ? "Women's mode enabled" : "Women's mode removed",
            'message' => $approved
                ? "You are approved for women's mode. Riders who choose it can now be matched with you."
                : "Your women's mode approval was removed. Contact support if this is a mistake.",
            'driver_id' => $driver->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Women's mode updated",
            'data' => new DriverResource($driver->fresh()->load('user')),
        ]);
    }

    public function suspend(int $id, Request $request): JsonResponse
    {
        $driver = Driver::find($id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $driver->update([
            'is_active' => false,
            'status' => 'suspended',
        ]);

        AuditLogService::log(
            'user_suspended',
            $request->user()->id,
            'admin',
            Driver::class,
            $driver->id,
            null,
            ['profile_type' => 'driver']
        );

        return response()->json([
            'success' => true,
            'message' => 'Driver suspended',
        ]);
    }

    public function reactivate(int $id, Request $request): JsonResponse
    {
        $driver = Driver::find($id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $driver->update([
            'is_active' => true,
            'status' => 'approved',
        ]);

        AuditLogService::log(
            'user_reactivated',
            $request->user()->id,
            'admin',
            Driver::class,
            $driver->id,
            null,
            ['profile_type' => 'driver']
        );

        return response()->json([
            'success' => true,
            'message' => 'Driver reactivated',
        ]);
    }

    public function block(int $id, Request $request): JsonResponse
    {
        $driver = Driver::with('user')->findOrFail($id);

        BanHistory::create([
            'user_id' => $driver->user_id,
            'action' => 'blocked',
            'reason' => $request->input('reason'),
            'acted_by' => $request->user()->id,
        ]);

        $driver->user()->update(['is_active' => false]);

        AuditLogService::log(
            'user_blocked',
            $request->user()->id,
            'admin',
            User::class,
            $driver->user_id,
            null,
            ['reason' => $request->input('reason'), 'profile_type' => 'driver']
        );

        return response()->json([
            'success' => true,
            'message' => 'Driver blocked',
        ]);
    }

    public function unblock(int $id, Request $request): JsonResponse
    {
        $driver = Driver::with('user')->findOrFail($id);

        BanHistory::create([
            'user_id' => $driver->user_id,
            'action' => 'unblocked',
            'reason' => $request->input('reason'),
            'acted_by' => $request->user()->id,
        ]);

        $driver->user()->update(['is_active' => true]);

        AuditLogService::log(
            'user_unblocked',
            $request->user()->id,
            'admin',
            User::class,
            $driver->user_id,
            null,
            ['reason' => $request->input('reason'), 'profile_type' => 'driver']
        );

        return response()->json([
            'success' => true,
            'message' => 'Driver unblocked',
        ]);
    }

    public function warnings(int $id): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => DriverWarning::where('driver_id', $id)->with('issuedBy')->latest()->get(),
        ]);
    }

    public function storeWarning(int $id, Request $request): JsonResponse
    {
        $request->validate(['reason' => 'required|string']);

        DriverWarning::create([
            'driver_id' => $id,
            'issued_by' => $request->user()->id,
            'reason' => $request->input('reason'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Warning issued',
        ]);
    }

    public function penalties(int $id): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => DriverPenalty::where('driver_id', $id)->with('issuedBy')->latest()->get(),
        ]);
    }

    public function storePenalty(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'reason' => 'required|string',
            'amount' => 'required|numeric|min:0',
        ]);

        DriverPenalty::create([
            'driver_id' => $id,
            'issued_by' => $request->user()->id,
            'reason' => $request->input('reason'),
            'amount' => $request->input('amount'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Penalty issued',
        ]);
    }

    public function rides(int $id): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => RideResource::collection(
                Ride::where('driver_id', $id)
                    ->with('rider', 'driver.user', 'vehicle', 'vehicleType', 'payment')
                    ->latest()
                    ->paginate(20)
            ),
        ]);
    }

    public function payments(int $id): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => PaymentResource::collection(
                Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $id))
                    ->with('ride.rider', 'ride.driver.user')
                    ->latest()
                    ->paginate(20)
            ),
        ]);
    }
}
