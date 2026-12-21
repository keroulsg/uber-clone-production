<?php

namespace App\Http\Controllers\Api\Driver;

use App\DTOs\UpdateDriverLocationDTO;
use App\Enums\PaymentStatus;
use App\Enums\RideStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateDriverLocationRequest;
use App\Http\Requests\UpdateDriverProfileRequest;
use App\Http\Resources\DriverResource;
use App\Http\Resources\RideBriefResource;
use App\Http\Resources\WalletResource;
use App\Models\Driver;
use App\Models\DriverBonusAward;
use App\Models\DriverDebt;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\Ride;
use App\Repositories\DriverRepository;
use App\Repositories\RideRepository;
use App\Repositories\WalletRepository;
use App\Services\AuditLogService;
use App\Services\DriverDebtService;
use App\Services\DriverSelfieService;
use App\Services\DriverService;
use App\Services\Settings\PlatformSettings;
use App\Support\InstaPayNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class DriverController extends Controller
{
    public function __construct(
        private DriverService $driverService,
        private DriverRepository $driverRepo,
        private RideRepository $rideRepo,
        private WalletRepository $walletRepo,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $driver = $this->driverService->getProfile($request->user()->id);

        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => new DriverResource($driver->load('user', 'vehicles.vehicleType')),
        ]);
    }

    public function update(UpdateDriverProfileRequest $request): JsonResponse
    {
        $this->driverService->updateProfile($request->user()->id, $request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Profile updated',
        ]);
    }

    public function debtStatus(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => app(DriverDebtService::class)->status($driver->id),
        ]);
    }

    public function toggleOnlineStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->is_active) {
            return response()->json(['success' => false, 'message' => 'Your account is blocked. Please contact support.'], 403);
        }

        $driver = $this->driverRepo->findByUserId($user->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver profile not found'], 404);
        }

        if ($driver->status !== 'approved') {
            return response()->json(['success' => false, 'message' => 'Your driver profile is not approved yet.'], 403);
        }

        if (! $driver->is_active) {
            return response()->json(['success' => false, 'message' => 'Your account is suspended. You cannot perform this action.'], 403);
        }

        // Selfie check: proof it is the account holder driving. Off unless the switch is on.
        if (! $driver->is_online && app(DriverSelfieService::class)->blocksGoingOnline($driver)) {
            return response()->json([
                'success' => false,
                'error_code' => 'SELFIE_REQUIRED',
                'message' => 'Send a selfie so we can confirm it is you before you go online.',
            ], 403);
        }

        // Debt limit blocking (configurable limit): locked until commission is paid
        $debtService = app(DriverDebtService::class);
        if (! $driver->is_online && $debtService->isLocked($driver->id)) {
            $status = $debtService->status($driver->id);

            return response()->json([
                'success' => false,
                'error_code' => 'DEBT_LIMIT_REACHED',
                'message' => 'Cannot go online. Your outstanding commission debt ('.$status['outstanding'].' EGP) exceeds the limit of '.$status['limit'].' EGP. Please settle your dues.',
                'data' => $status,
            ], 403);
        }

        $isOnline = $this->driverService->toggleOnline($user->id);

        return response()->json([
            'success' => true,
            'message' => $isOnline ? 'You are now online' : 'You are now offline',
            'is_online' => $isOnline,
        ]);
    }

    /** The selfie an admin looks at to confirm the account holder is the one driving. */
    /**
     * What the captain app asks when it opens: is a selfie needed now, and what is on file.
     * The photo is asked once per validity period, not on every ride.
     */
    public function selfieStatus(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $required = app(DriverSelfieService::class)->required();
        $status = (string) ($driver->selfie_status ?: 'none');
        $expiresAt = $driver->selfie_expires_at ? Carbon::parse($driver->selfie_expires_at) : null;
        $submittedAt = $driver->selfie_submitted_at ? Carbon::parse($driver->selfie_submitted_at) : null;
        $reviewedAt = $driver->selfie_reviewed_at ? Carbon::parse($driver->selfie_reviewed_at) : null;
        $expired = $expiresAt !== null && $expiresAt->isPast();
        $approvedAndFresh = $status === 'approved' && ! $expired;

        return response()->json(['success' => true, 'data' => [
            'required' => $required,
            'needs_selfie' => $required && ! $approvedAndFresh && $status !== 'pending',
            'status' => $expired && $status === 'approved' ? 'expired' : $status,
            'submitted_at' => $submittedAt?->toIso8601String(),
            'reviewed_at' => $reviewedAt?->toIso8601String(),
            'expires_at' => $expiresAt?->toIso8601String(),
            'valid_days' => PlatformSettings::int('selfie_valid_days'),
            'rejection_reason' => $driver->selfie_rejection_reason,
        ]]);
    }

    public function submitSelfie(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        try {
            $driver = app(DriverSelfieService::class)->submit($driver, $request->file('file'));
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }

        return response()->json(['success' => true, 'message' => 'Selfie sent for review', 'data' => [
            'status' => $driver->selfie_status,
            'submitted_at' => $driver->selfie_submitted_at?->toIso8601String(),
        ]]);
    }

    public function updateLocation(UpdateDriverLocationRequest $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $dto = UpdateDriverLocationDTO::fromRequest($request->validated(), $driver->id);
        if (! $this->driverService->updateLocation($dto)) {
            return response()->json(['success' => false, 'message' => 'Location rejected', 'code' => 'LOCATION_IMPLAUSIBLE'], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Location updated',
        ]);
    }

    public function earnings(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $allPayments = Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $driver->id))
            ->where('status', PaymentStatus::Completed);

        if ($request->filled('from')) {
            $allPayments->whereDate('paid_at', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $allPayments->whereDate('paid_at', '<=', $request->to);
        }

        $totalEarnings = (float) $allPayments->sum('driver_amount');
        $cashPayments = (clone $allPayments)->where('payment_method', 'cash');
        $walletPayments = (clone $allPayments)->where('payment_method', 'wallet');
        $cashCollected = (float) $cashPayments->sum('amount');
        $walletEarnings = (float) $walletPayments->sum('driver_amount');

        $now = now();
        $todayEarnings = (float) (clone $allPayments)->whereDate('paid_at', $now->toDateString())->sum('driver_amount');
        $weekEarnings = (float) (clone $allPayments)->whereBetween('paid_at', [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()])->sum('driver_amount');
        $monthEarnings = (float) (clone $allPayments)->whereMonth('paid_at', $now->month)->whereYear('paid_at', $now->year)->sum('driver_amount');

        $recentTransactions = $allPayments->latest()->take(10)->get()->map(fn ($p) => [
            'id' => (string) $p->id,
            'amount' => (float) $p->driver_amount,
            'type' => 'credit',
            'description' => 'Ride payment #'.($p->ride_id ?? ''),
            'status' => $p->status->value,
            'createdAt' => $p->paid_at?->toISOString(),
        ]);

        $chartData = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = $now->copy()->subDays($i);
            $dayEarnings = (float) (clone $allPayments)->whereDate('paid_at', $date->toDateString())->sum('driver_amount');
            $chartData[] = ['label' => $date->format('Y-m-d'), 'amount' => $dayEarnings];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'today' => $todayEarnings,
                'weekly' => $weekEarnings,
                'monthly' => $monthEarnings,
                'total' => $totalEarnings,
                'todayTrips' => (clone $allPayments)->whereDate('paid_at', $now->toDateString())->count(),
                'weeklyTrips' => (clone $allPayments)->whereBetween('paid_at', [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()])->count(),
                'totalTrips' => (clone $allPayments)->count(),
                'cashCollected' => $cashCollected,
                'walletEarnings' => $walletEarnings,
                'currentBalance' => (float) $driver->current_balance,
                'outstandingDebt' => (float) DriverDebt::where('driver_id', $driver->id)->whereNull('paid_at')->sum('amount'),
                'outstandingCommission' => (float) DriverDebt::where('driver_id', $driver->id)->whereNull('paid_at')->where('type', 'commission')->sum('amount'),
                'cashChangeLiability' => (float) DriverDebt::where('driver_id', $driver->id)->whereNull('paid_at')->where('type', 'cash_change_liability')->sum('amount'),
                'todayCommission' => (float) DriverDebt::where('driver_id', $driver->id)->whereNull('paid_at')->where('type', 'commission')->whereDate('created_at', now()->toDateString())->sum('amount'),
                'breakdown' => [
                    'baseFare' => $totalEarnings,
                    'tips' => 0,
                    // Trip bonuses the owner set: real money credited to the captain, so it shows here.
                    'bonuses' => (float) DriverBonusAward::where('driver_id', $driver->id)->sum('amount'),
                ],
                'chartData' => $chartData,
                'recentTransactions' => $recentTransactions,
            ],
        ]);
    }

    public function performance(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $allPayments = Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $driver->id))
            ->where('status', PaymentStatus::Completed);
        $todayEarnings = (float) (clone $allPayments)->whereDate('paid_at', now()->toDateString())->sum('driver_amount');
        $weekEarnings = (float) (clone $allPayments)->whereBetween('paid_at', [now()->startOfWeek()->toDateString(), now()->endOfWeek()->toDateString()])->sum('driver_amount');

        $rides = Ride::where('driver_id', $driver->id)->get();
        $completed = $rides->where('status', RideStatus::RideCompleted->value)->count();
        $total = $rides->count();

        return response()->json([
            'success' => true,
            'data' => [
                'acceptanceRate' => (float) $driver->acceptance_rate,
                'completionRate' => $total > 0 ? round(($completed / $total) * 100, 1) : 0,
                'averageRating' => (float) $driver->average_rating,
                'totalRides' => $total,
                'completedRides' => $completed,
                'todayEarnings' => $todayEarnings,
                'weeklyEarnings' => $weekEarnings,
            ],
        ]);
    }

    public function rideHistory(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $rides = $this->rideRepo->findByDriver($driver->id);

        return response()->json([
            'success' => true,
            'data' => RideBriefResource::collection($rides),
        ]);
    }

    public function nearby(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [],
        ]);
    }

    public function uploadDocument(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $validated = $request->validate([
            'type' => 'required|string|in:license_front,license_back,identity_front,identity_back,criminal_record',
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ]);

        $columnMap = [
            'license_front' => 'license_front_image',
            'license_back' => 'license_back_image',
            'identity_front' => 'identity_front_image',
            'identity_back' => 'identity_back_image',
            'criminal_record' => 'criminal_record',
            'selfie' => 'selfie_path',
        ];

        $column = $columnMap[$validated['type']];
        $file = $validated['file'];
        $filename = $driver->id.'_'.$validated['type'].'_'.time().'.'.$file->extension();
        $path = $file->storeAs('driver-documents', $filename, 'local');

        if (! $path) {
            return response()->json(['success' => false, 'message' => 'Failed to store file'], 500);
        }

        $driver->update([$column => $path]);

        // A rejected captain who uploads a new photo is asking for another look, so put the
        // set back in the review queue. An approved captain's new document is noted but does
        // not take them offline while the admin looks at it.
        $documents = $driver->documentReview();
        $reviewStatus = $documents['status'] ?? null;
        if ($reviewStatus === 'rejected') {
            $documents['status'] = 'pending_review';
            $documents['submitted_at'] = now()->toIso8601String();
            $documents['rejection_reason'] = null;
            $documents['reviewed_at'] = null;
            $documents['reviewed_by'] = null;
            $driver->update(['verification_document' => $documents]);
        } elseif ($reviewStatus === 'approved') {
            $documents['documents_updated_at'] = now()->toIso8601String();
            $driver->update(['verification_document' => $documents]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Document uploaded',
            'data' => new DriverResource($driver->fresh()->load('user', 'vehicles.vehicleType')),
        ]);
    }

    public function downloadDocument(Request $request, int $driverId, string $type)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        $driver = $this->driverRepo->findById($driverId);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $isAdmin = $user->isAdmin();
        $isOwner = $driver->user_id === $user->id;

        if (! $isAdmin && ! $isOwner) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $columnMap = [
            'license_front' => 'license_front_image',
            'license_back' => 'license_back_image',
            'identity_front' => 'identity_front_image',
            'identity_back' => 'identity_back_image',
            'criminal_record' => 'criminal_record',
        ];

        if (! array_key_exists($type, $columnMap)) {
            return response()->json(['success' => false, 'message' => 'Invalid document type'], 400);
        }

        $path = $driver->{$columnMap[$type]};

        if (! $path) {
            return response()->json(['success' => false, 'message' => 'Document not uploaded'], 404);
        }

        // Prevent path traversal
        if (str_contains($path, '..') || (! str_starts_with($path, 'driver-documents/') && ! str_starts_with($path, 'driver-selfies/'))) {
            return response()->json(['success' => false, 'message' => 'Invalid file path'], 400);
        }

        if (Storage::disk('local')->exists($path)) {
            return Storage::disk('local')->response($path);
        }

        if (Storage::disk('public')->exists($path)) {
            return Storage::disk('public')->response($path);
        }

        return response()->json(['success' => false, 'message' => 'File not found'], 404);
    }

    public function submitVerification(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $requiredDocs = [
            'license_front_image',
            'license_back_image',
            'identity_front_image',
            'identity_back_image',
            'criminal_record',
        ];

        $missing = [];
        foreach ($requiredDocs as $doc) {
            if (empty($driver->$doc)) {
                $missing[] = $doc;
            }
        }

        if (! empty($missing)) {
            return response()->json([
                'success' => false,
                'message' => 'Please upload all required documents before submitting verification.',
            ], 422);
        }

        $driver->update([
            'verification_document' => [
                'status' => 'pending_review',
                'submitted_at' => now()->toIso8601String(),
                'reviewed_at' => null,
                'reviewed_by' => null,
                'rejection_reason' => null,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Verification submitted. Awaiting admin review.',
            'data' => new DriverResource($driver->fresh()->load('user', 'vehicles.vehicleType')),
        ]);
    }

    public function payout(Request $request): JsonResponse
    {
        if ($request->isMethod('post')) {
            $request->validate([
                'payout_method' => 'required|string',
                'payout_phone' => 'required|string',
                'payout_account_name' => 'nullable|string',
            ]);

            $driver = $this->driverRepo->findByUserId($request->user()->id);
            $data = $request->only(['payout_method', 'payout_phone', 'payout_account_name']);

            if (($data['payout_method'] ?? null) === 'instapay') {
                $number = InstaPayNumber::normalize($data['payout_phone']);
                if (! $number) {
                    return response()->json([
                        'success' => false,
                        'code' => 'INSTAPAY_NUMBER_INVALID',
                        'message' => 'Enter an Egyptian mobile number (01xxxxxxxxx) or an InstaPay address (name@instapay).',
                    ], 422);
                }
                $data['payout_phone'] = $number;

                if ($driver && $driver->payout_phone !== $number) {
                    // Rider is paying this number right now: it cannot change until the trip ends
                    $liveInstapay = Ride::where('driver_id', $driver->id)->where('payment_method', 'instapay')
                        ->whereIn('status', [RideStatus::DriverAssigned, RideStatus::DriverArrived, RideStatus::RideStarted])->exists();
                    if ($liveInstapay) {
                        return response()->json(['success' => false, 'code' => 'INSTAPAY_NUMBER_LOCKED', 'message' => 'You cannot change your InstaPay number during an InstaPay trip.'], 409);
                    }
                    // Same number on several captains is a fraud signal: allowed, but logged for review
                    $shared = Driver::where('payout_phone', $number)->where('id', '!=', $driver->id)->count();
                    if ($shared > 0) {
                        Log::channel('security')->warning('instapay_number_shared', ['driver_id' => $driver->id, 'also_used_by' => $shared]);
                        AuditLogService::log('instapay_number_shared', $request->user()->id, 'driver', Driver::class, $driver->id, null, ['also_used_by' => $shared]);
                    }
                }
            }

            if ($driver) {
                $driver->update($data);
            }

            return response()->json([
                'success' => true,
                'message' => 'Payout info updated',
            ]);
        }

        $driver = $this->driverRepo->findByUserId($request->user()->id);

        return response()->json([
            'success' => true,
            'data' => [
                'payout_method' => $driver?->payout_method,
                'payout_phone' => $driver?->payout_phone,
                'payout_account_name' => $driver?->payout_account_name,
            ],
        ]);
    }

    public function updatePayout(Request $request): JsonResponse
    {
        return $this->payout($request);
    }

    public function wallet(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $wallet = $this->walletRepo->findByUser($request->user()->id);

        $allCompletedPayments = Payment::whereHas('ride', fn ($q) => $q->where('driver_id', $driver->id))
            ->where('status', PaymentStatus::Completed);
        $totalEarnings = (float) (clone $allCompletedPayments)->sum('driver_amount');
        $cashCollected = (float) (clone $allCompletedPayments)->where('payment_method', 'cash')->sum('amount');
        $walletEarnings = (float) (clone $allCompletedPayments)->where('payment_method', 'wallet')->sum('driver_amount');

        $now = now();
        $todayEarnings = (float) (clone $allCompletedPayments)->whereDate('paid_at', $now->toDateString())->sum('driver_amount');
        $weekEarnings = (float) (clone $allCompletedPayments)->whereBetween('paid_at', [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()])->sum('driver_amount');

        $unpaidDebts = DriverDebt::where('driver_id', $driver->id)->whereNull('paid_at');
        $debts = [
            'outstanding_debt' => (float) (clone $unpaidDebts)->sum('amount'),
            'unpaid_commission' => (float) (clone $unpaidDebts)->where('type', 'commission')->sum('amount'),
            'cash_change_liability' => (float) (clone $unpaidDebts)->where('type', 'cash_change_liability')->sum('amount'),
            'today_commission' => (float) (clone $unpaidDebts)->where('type', 'commission')->whereDate('created_at', $now->toDateString())->sum('amount'),
            'weekly_commission' => (float) (clone $unpaidDebts)->where('type', 'commission')->whereBetween('created_at', [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()])->sum('amount'),
            'monthly_commission' => (float) (clone $unpaidDebts)->where('type', 'commission')->whereMonth('created_at', $now->month)->sum('amount'),
            'last_debt_at' => DriverDebt::where('driver_id', $driver->id)->latest()->first()?->created_at?->toISOString(),
        ];

        $transactions = LedgerEntry::where('user_id', $request->user()->id)
            ->latest()
            ->take(20)
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'type' => $e->type,
                'amount' => (float) $e->amount,
                'balance_before' => (float) $e->balance_before,
                'balance_after' => (float) $e->balance_after,
                'description' => $e->description,
                'reference_type' => $e->reference_type,
                'reference_id' => $e->reference_id,
                'created_at' => $e->created_at?->toISOString(),
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'wallet' => $wallet ? new WalletResource($wallet) : null,
                'balance' => $wallet ? (float) $wallet->balance : 0,
                'today_earnings' => $todayEarnings,
                'weekly_earnings' => $weekEarnings,
                'total_earnings' => $totalEarnings,
                'cash_collected' => $cashCollected,
                'wallet_earnings' => $walletEarnings,
                'debts' => $debts,
                'transactions' => $transactions,
            ],
        ]);
    }
}
