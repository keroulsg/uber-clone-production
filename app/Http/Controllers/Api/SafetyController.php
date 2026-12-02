<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\NotifySosContacts;
use App\Models\EmergencyContact;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\SosAlert;
use App\Models\TripShare;
use App\Models\User;
use App\Services\Otp\OtpService;
use App\Services\TripShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SafetyController extends Controller
{
    public function __construct(private TripShareService $shares) {}

    public function contacts(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => EmergencyContact::where('user_id', $request->user()->id)->orderBy('id')->get(['id', 'name', 'phone'])]);
    }

    public function addContact(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'phone' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9 \-]{8,20}$/']]);
        $data['phone'] = OtpService::normalizePhone($data['phone']);

        $count = EmergencyContact::where('user_id', $request->user()->id)->count();
        if ($count >= (int) config('safety.max_contacts', 5)) {
            return response()->json(['success' => false, 'message' => 'You can save up to '.config('safety.max_contacts', 5).' emergency contacts'], 422);
        }
        if (EmergencyContact::where('user_id', $request->user()->id)->where('phone', $data['phone'])->exists()) {
            return response()->json(['success' => false, 'message' => 'This number is already saved'], 422);
        }

        $c = EmergencyContact::create($data + ['user_id' => $request->user()->id]);

        return response()->json(['success' => true, 'data' => $c->only('id', 'name', 'phone')], 201);
    }

    public function deleteContact(int $id, Request $request): JsonResponse
    {
        $n = EmergencyContact::where('id', $id)->where('user_id', $request->user()->id)->delete();

        return $n ? response()->json(['success' => true]) : response()->json(['success' => false, 'message' => 'Not found'], 404);
    }

    public function share(int $rideId, Request $request): JsonResponse
    {
        $ride = Ride::with('driver')->find($rideId);
        if (! $ride || ! $this->shares->userInRide($request->user()->id, $ride)) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }
        $share = $this->shares->create($ride, $request->user()->id);

        return response()->json(['success' => true, 'data' => ['url' => $this->shares->url($share), 'token' => $share->token, 'expires_at' => $share->expires_at->toISOString()]], 201);
    }

    public function revokeShare(int $rideId, Request $request): JsonResponse
    {
        TripShare::where('ride_id', $rideId)->where('user_id', $request->user()->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

        return response()->json(['success' => true]);
    }

    /** Public, no login. Unknown, revoked and expired tokens all look the same. */
    public function publicView(string $token): JsonResponse
    {
        $share = TripShare::where('token', $token)->first();
        if (! $share || ! $share->isLive()) {
            return response()->json(['success' => false, 'message' => 'This link is no longer available'], 404);
        }

        return response()->json(['success' => true, 'data' => $this->shares->view($share)]);
    }

    public function sos(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ride_id' => 'nullable|integer',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'note' => 'nullable|string|max:500',
        ]);
        $user = $request->user();

        $ride = null;
        $role = 'rider';
        if (! empty($data['ride_id'])) {
            $ride = Ride::with('driver')->find($data['ride_id']);
            if (! $ride || ! $this->shares->userInRide($user->id, $ride)) {
                return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
            }
            $role = $ride->rider_id === $user->id ? 'rider' : 'driver';
        } elseif ($user->driver) {
            $role = 'driver';
        }

        // One open alert per user: pressing again updates the position instead of paging admins twice
        $alert = SosAlert::where('user_id', $user->id)->where('status', 'open')->latest('id')->first();
        $fresh = ! $alert;
        $token = $ride ? $this->shares->create($ride, $user->id)->token : null;
        if ($alert) {
            $alert->update(['latitude' => $data['latitude'], 'longitude' => $data['longitude'], 'note' => $data['note'] ?? $alert->note]);
        } else {
            $alert = SosAlert::create([
                'user_id' => $user->id, 'ride_id' => $ride?->id, 'role' => $role,
                'latitude' => $data['latitude'], 'longitude' => $data['longitude'], 'note' => $data['note'] ?? null,
                'share_token' => $token,
            ]);

            foreach (User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))->get(['id']) as $admin) {
                Notification::create([
                    'type' => 'sos_alert',
                    'notifiable_type' => User::class,
                    'notifiable_id' => $admin->id,
                    'data' => ['alert_id' => $alert->id, 'ride_id' => $ride?->id, 'user' => $user->name, 'role' => $role, 'lat' => (float) $data['latitude'], 'lng' => (float) $data['longitude'], 'message' => "SOS from {$user->name} ({$role})"],
                ]);
            }
            NotifySosContacts::dispatch($alert->id);
        }

        return response()->json(['success' => true, 'message' => $fresh ? 'Emergency alert sent' : 'Location updated', 'data' => [
            'id' => $alert->id,
            'status' => $alert->status,
            'share_url' => $alert->share_token ? $this->shares->url($alert->share_token) : null,
            'emergency_numbers' => config('safety.emergency_numbers'),
        ]], $fresh ? 201 : 200);
    }

    public function mySos(Request $request): JsonResponse
    {
        $alert = SosAlert::where('user_id', $request->user()->id)->latest('id')->first();

        return response()->json(['success' => true, 'data' => $alert ? $alert->only('id', 'status', 'contacts_total', 'contacts_notified', 'created_at') : null]);
    }

    /* Admin */
    public function adminIndex(Request $request): JsonResponse
    {
        $rows = SosAlert::with('user:id,name,phone', 'ride:id,booking_id,status')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->latest('id')->limit(100)->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function adminAcknowledge(int $id, Request $request): JsonResponse
    {
        return $this->transition($id, $request, 'acknowledged', 'acknowledged_at', ['open']);
    }

    public function adminResolve(int $id, Request $request): JsonResponse
    {
        return $this->transition($id, $request, 'resolved', 'resolved_at', ['open', 'acknowledged']);
    }

    private function transition(int $id, Request $request, string $to, string $col, array $from): JsonResponse
    {
        $alert = SosAlert::find($id);
        if (! $alert) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }
        if (! in_array($alert->status, $from, true)) {
            return response()->json(['success' => false, 'message' => "Alert is already {$alert->status}"], 409);
        }
        $alert->update(['status' => $to, $col => now(), 'handled_by' => $request->user()->id]);

        return response()->json(['success' => true, 'data' => $alert->fresh()]);
    }
}
