<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CallSession;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\Setting;
use App\Models\User;
use App\Services\CallService;
use App\Services\ChildRideService;
use App\Services\DriverSelfieService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** Captain selfie checks and masked-call sessions, plus the two switches that turn them on. */
class AdminSafetyController extends Controller
{
    public function selfieChecks(Request $request): JsonResponse
    {
        $pending = Driver::with('user:id,name,phone')
            ->where('selfie_status', 'pending')
            ->latest('selfie_submitted_at')
            ->take(50)
            ->get()
            ->map(fn (Driver $d) => $this->selfieRow($d));

        $recent = Driver::with('user:id,name,phone')
            ->whereIn('selfie_status', ['approved', 'rejected'])
            ->latest('selfie_reviewed_at')
            ->take(20)
            ->get()
            ->map(fn (Driver $d) => $this->selfieRow($d));

        return response()->json(['success' => true, 'data' => [
            'required' => app(DriverSelfieService::class)->required(),
            'pending' => $pending,
            'recent' => $recent,
        ]]);
    }

    public function reviewSelfie(int $id, Request $request): JsonResponse
    {
        $driver = Driver::find($id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $validated = $request->validate([
            'approved' => 'required|boolean',
            'reason' => 'nullable|string|max:300',
        ]);

        $driver = app(DriverSelfieService::class)->review(
            $driver,
            (bool) $validated['approved'],
            $validated['reason'] ?? null,
            (int) $request->user()->id,
        );

        Notification::create([
            'type' => $validated['approved'] ? 'selfie_approved' : 'selfie_rejected',
            'notifiable_type' => User::class,
            'notifiable_id' => $driver->user_id,
            'data' => [
                'message' => $validated['approved']
                    ? 'Your selfie was approved.'
                    : 'Your selfie was rejected: '.($validated['reason'] ?? 'send a clearer photo.'),
            ],
        ]);

        return response()->json(['success' => true, 'message' => 'Selfie reviewed', 'data' => $this->selfieRow($driver->fresh()->load('user:id,name,phone'))]);
    }

    /** Captains who stood still on an active ride and did not answer the check. */
    public function safetyAlerts(): JsonResponse
    {
        $alerts = Ride::whereNotNull('stationary_alert_at')
            ->latest('stationary_alert_at')
            ->take(50)
            ->get()
            ->map(function (Ride $ride) {
                $captainUserId = $ride->driver_id ? Driver::whereKey($ride->driver_id)->value('user_id') : null;
                $captain = $captainUserId ? User::find($captainUserId, ['id', 'name', 'phone']) : null;
                $rider = $ride->rider_id ? User::find($ride->rider_id, ['id', 'name', 'phone']) : null;

                $since = $this->timeOf($ride, 'stationary_since');
                $alerted = $this->timeOf($ride, 'stationary_alert_at');

                return [
                    'ride_id' => (string) $ride->id,
                    'status' => (string) ($ride->getAttributes()['status'] ?? ''),
                    'child_ride' => (bool) $ride->unaccompanied_child,
                    'captain' => $captain?->name,
                    'captain_phone' => $captain?->phone,
                    'rider' => $rider?->name,
                    'rider_phone' => $rider?->phone,
                    'stationary_since' => $since?->toIso8601String(),
                    'prompted_at' => $this->timeOf($ride, 'stationary_prompt_at')?->toIso8601String(),
                    'alerted_at' => $alerted?->toIso8601String(),
                    'answered_at' => $this->timeOf($ride, 'stationary_ack_at')?->toIso8601String(),
                    'minutes_stationary' => $since ? (int) round($since->diffInSeconds($alerted ?? now()) / 60) : null,
                ];
            });

        return response()->json(['success' => true, 'data' => [
            'count' => $alerts->count(),
            'alerts' => $alerts,
        ]]);
    }

    private function timeOf(Ride $ride, string $column): ?Carbon
    {
        $value = $ride->getAttributes()[$column] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof \DateTimeInterface ? Carbon::instance($value) : Carbon::parse((string) $value);
    }

    public function callSessions(Request $request): JsonResponse
    {
        $sessions = CallSession::latest('id')->take(50)->get()->map(fn (CallSession $s) => [
            'id' => $s->id,
            'ride_id' => $s->ride_id,
            'caller_role' => $s->caller_role,
            'kind' => $s->kind,
            'provider' => $s->provider,
            'status' => $s->status,
            'started_at' => $s->started_at?->toIso8601String(),
            'expires_at' => $s->expires_at?->toIso8601String(),
        ]);

        return response()->json(['success' => true, 'data' => [
            'enabled' => app(CallService::class)->enabled(),
            'provider' => config('calls.provider'),
            'today' => CallSession::whereDate('started_at', now()->toDateString())->count(),
            'total' => CallSession::count(),
            'sessions' => $sessions,
        ]]);
    }

    /** The three switches as they stand right now, for the admin panel to draw. */
    public function switchState(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'selfie_check_required' => app(DriverSelfieService::class)->required(),
            'in_app_calls_enabled' => app(CallService::class)->enabled(),
            'child_rides_enabled' => app(ChildRideService::class)->enabled(),
        ]]);
    }

    /** The two switches, kept in settings so they can be flipped without a deploy. */
    public function switches(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'selfie_check_required' => 'nullable|boolean',
            'masked_calls_enabled' => 'nullable|boolean',
            'in_app_calls_enabled' => 'nullable|boolean',
            'child_rides_enabled' => 'nullable|boolean',
        ]);

        foreach ($validated as $key => $value) {
            if ($value === null) {
                continue;
            }
            Setting::updateOrCreate(['key' => $key], ['value' => $value ? '1' : '0']);
        }

        return response()->json(['success' => true, 'data' => [
            'selfie_check_required' => app(DriverSelfieService::class)->required(),
            'in_app_calls_enabled' => app(CallService::class)->enabled(),
            'child_rides_enabled' => app(ChildRideService::class)->enabled(),
        ]]);
    }

    /**
     * The selfie image itself. Reachable only through the short-lived signed link the admin
     * panel builds, so the <img> tag works without an API token in the browser and nobody
     * can guess the address.
     */
    public function selfieImage(int $driverId)
    {
        $driver = Driver::find($driverId);
        if (! $driver || ! $driver->selfie_path) {
            return response()->json(['success' => false, 'message' => 'No selfie'], 404);
        }

        $path = $driver->selfie_path;
        if (str_contains($path, '..') || ! str_starts_with($path, 'driver-selfies/')) {
            return response()->json(['success' => false, 'message' => 'Invalid file path'], 400);
        }

        if (! Storage::disk('local')->exists($path)) {
            return response()->json(['success' => false, 'message' => 'File not found'], 404);
        }

        return Storage::disk('local')->response($path);
    }

    private function selfieRow(Driver $driver): array
    {
        return [
            'driver_id' => (string) $driver->id,
            'name' => $driver->user?->name,
            'phone' => $driver->user?->phone,
            'status' => $driver->selfie_status,
            'submitted_at' => $driver->selfie_submitted_at?->toIso8601String(),
            'reviewed_at' => $driver->selfie_reviewed_at?->toIso8601String(),
            'rejection_reason' => $driver->selfie_rejection_reason,
            'expires_at' => $driver->selfie_expires_at?->toIso8601String(),
            'photo_url' => $driver->selfie_path
                ? URL::temporarySignedRoute('safety.selfie', now()->addMinutes(10), ['driverId' => $driver->id])
                : null,
        ];
    }
}
