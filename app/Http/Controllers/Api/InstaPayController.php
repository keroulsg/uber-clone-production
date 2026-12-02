<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\InstapayConfirmation;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\RiderPenalty;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Loyalty\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * InstaPay trips: the rider pays the captain directly, outside the app. This records who says what
 * (paid / received / disputed) with an optional proof, so an admin can settle a disagreement.
 * The platform never touches the money.
 */
class InstaPayController extends Controller
{
    /** @return array{0: Ride, 1: string}|JsonResponse  [ride, role] where role is rider|captain */
    private function party(Request $request, int $rideId): array|JsonResponse
    {
        $ride = Ride::find($rideId);
        if (! $ride || $ride->payment_method !== 'instapay' || ! $ride->driver_id) {
            return $this->fail('Not found', 404);
        }
        $uid = $request->user()->id;
        if ($ride->rider_id === $uid) {
            return [$ride, 'rider'];
        }
        if (Driver::where('id', $ride->driver_id)->value('user_id') === $uid) {
            return [$ride, 'captain'];
        }

        return $this->fail('Forbidden', 403);
    }

    private function fail(string $message, int $status, ?string $code = null): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'code' => $code ?? ($status === 404 ? 'NOT_FOUND' : ($status === 403 ? 'FORBIDDEN' : 'ERROR'))], $status);
    }

    private function record(Ride $ride): InstapayConfirmation
    {
        return InstapayConfirmation::firstOrCreate(['ride_id' => $ride->id], [
            'rider_id' => $ride->rider_id,
            'driver_id' => $ride->driver_id,
            'amount' => max(0, (float) ($ride->actual_fare ?? $ride->agreed_fare ?? 0) - LoyaltyService::discountFor($ride)),
            'payee_number' => (string) Driver::where('id', $ride->driver_id)->value('payout_phone'),
        ]);
    }

    public function show(Request $request, int $rideId): JsonResponse
    {
        $p = $this->party($request, $rideId);
        if ($p instanceof JsonResponse) {
            return $p;
        }

        return response()->json(['success' => true, 'data' => $this->payload($this->record($p[0]))]);
    }

    public function paid(Request $request, int $rideId): JsonResponse
    {
        $p = $this->party($request, $rideId);
        if ($p instanceof JsonResponse) {
            return $p;
        }
        [$ride, $role] = $p;
        if ($role !== 'rider') {
            return $this->fail('Only the rider can say they paid', 403);
        }
        $data = $request->validate([
            'reference' => 'nullable|string|max:60|regex:/^[\p{L}\p{N} _\-.\/]+$/u',
            'proof' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:4096',
        ]);

        $c = $this->record($ride);
        if (in_array($c->status, ['confirmed', 'resolved_paid', 'resolved_unpaid'], true)) {
            return $this->fail('This payment is already settled', 409, 'ALREADY_SETTLED');
        }

        $update = ['status' => $c->status === 'disputed' ? 'disputed' : 'rider_paid', 'rider_paid_at' => now(), 'reference' => $data['reference'] ?? $c->reference];
        if ($request->hasFile('proof')) {
            $file = $request->file('proof');
            $update['proof_hash'] = hash_file('sha256', $file->getRealPath());
            // Private disk, random name: never served from a public URL
            $update['proof_path'] = $file->storeAs('instapay-proofs', bin2hex(random_bytes(16)).'.'.$file->extension(), 'local');
            if (InstapayConfirmation::where('proof_hash', $update['proof_hash'])->where('id', '!=', $c->id)->exists()) {
                Log::channel('security')->warning('instapay_proof_reused', ['ride_id' => $ride->id, 'rider_id' => $ride->rider_id]);
            }
        }
        $c->update($update);

        $this->notify(Driver::where('id', $ride->driver_id)->value('user_id'), 'instapay_rider_paid', $ride, 'The rider says they paid you by InstaPay. Check your account and confirm.');

        return response()->json(['success' => true, 'data' => $this->payload($c->fresh())]);
    }

    public function received(Request $request, int $rideId): JsonResponse
    {
        $p = $this->party($request, $rideId);
        if ($p instanceof JsonResponse) {
            return $p;
        }
        [$ride, $role] = $p;
        if ($role !== 'captain') {
            return $this->fail('Only the captain can confirm receiving the money', 403);
        }
        $c = $this->record($ride);
        if (in_array($c->status, ['resolved_paid', 'resolved_unpaid'], true)) {
            return $this->fail('This payment was already settled by support', 409, 'ALREADY_SETTLED');
        }
        $c->update(['status' => 'confirmed', 'captain_confirmed_at' => now()]);
        $this->notify($ride->rider_id, 'instapay_confirmed', $ride, 'The captain confirmed your InstaPay payment. Thank you!');

        return response()->json(['success' => true, 'data' => $this->payload($c->fresh())]);
    }

    public function dispute(Request $request, int $rideId): JsonResponse
    {
        $p = $this->party($request, $rideId);
        if ($p instanceof JsonResponse) {
            return $p;
        }
        [$ride, $role] = $p;
        $data = $request->validate(['reason' => 'required|string|min:3|max:500']);
        $c = $this->record($ride);
        if (in_array($c->status, ['confirmed', 'resolved_paid', 'resolved_unpaid'], true)) {
            return $this->fail('This payment is already settled', 409, 'ALREADY_SETTLED');
        }
        $c->update(['status' => 'disputed', 'disputed_by' => $role, 'dispute_reason' => $data['reason'], 'disputed_at' => now()]);
        AuditLogService::log('instapay_disputed', $request->user()->id, $role, InstapayConfirmation::class, $c->id, (float) $c->amount, ['ride_id' => $ride->id]);

        $other = $role === 'rider' ? Driver::where('id', $ride->driver_id)->value('user_id') : $ride->rider_id;
        $this->notify($other, 'instapay_disputed', $ride, 'The InstaPay payment for this trip was disputed. Support will review it.');

        // Repeated disputes by the same person are a fraud signal
        $mine = InstapayConfirmation::where('disputed_by', $role)
            ->where($role === 'rider' ? 'rider_id' : 'driver_id', $role === 'rider' ? $ride->rider_id : $ride->driver_id)
            ->where('disputed_at', '>=', now()->subDays(30))->count();
        if ($mine >= (int) config('security.instapay_dispute_alert', 3)) {
            Log::channel('security')->warning('instapay_repeated_disputes', ['role' => $role, 'user_id' => $request->user()->id, 'count_30d' => $mine]);
        }

        return response()->json(['success' => true, 'data' => $this->payload($c->fresh())]);
    }

    public function proof(Request $request, int $rideId)
    {
        $ride = Ride::find($rideId);
        if (! $ride) {
            return $this->fail('Not found', 404);
        }
        $isAdmin = $request->user()->hasRole('admin');
        if (! $isAdmin) {
            $p = $this->party($request, $rideId);
            if ($p instanceof JsonResponse) {
                return $p;
            }
        }
        $c = InstapayConfirmation::where('ride_id', $rideId)->first();
        if (! $c || ! $c->proof_path || ! Storage::disk('local')->exists($c->proof_path)) {
            return $this->fail('No proof uploaded', 404);
        }

        return Storage::disk('local')->response($c->proof_path, null, ['Cache-Control' => 'private, no-store']);
    }

    // ---- Admin review queue ----

    public function adminIndex(Request $request): JsonResponse
    {
        $status = $request->query('status', 'disputed');
        $rows = InstapayConfirmation::when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderByDesc('disputed_at')->orderByDesc('id')->paginate(20);

        return response()->json(['success' => true, 'data' => $rows->getCollection()->map(fn ($c) => $this->adminPayload($c))->values(), 'meta' => ['page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()]]);
    }

    public function adminShow(int $id): JsonResponse
    {
        $c = InstapayConfirmation::find($id);

        return $c ? response()->json(['success' => true, 'data' => $this->adminPayload($c)]) : $this->fail('Not found', 404);
    }

    public function adminResolve(Request $request, int $id): JsonResponse
    {
        $c = InstapayConfirmation::find($id);
        if (! $c) {
            return $this->fail('Not found', 404);
        }
        $data = $request->validate(['outcome' => 'required|in:paid,unpaid', 'note' => 'nullable|string|max:500']);
        if ($c->status !== 'disputed') {
            return $this->fail('Only disputed payments can be resolved', 409, 'NOT_DISPUTED');
        }
        $c->update([
            'status' => $data['outcome'] === 'paid' ? 'resolved_paid' : 'resolved_unpaid',
            'resolved_by' => $request->user()->id, 'resolved_at' => now(), 'resolution_note' => $data['note'] ?? null,
        ]);
        // Unpaid: the rider owes the fare. It is tracked as a rider fee, never charged by the platform.
        if ($data['outcome'] === 'unpaid' && ! RiderPenalty::where('ride_id', $c->ride_id)->where('reason', 'InstaPay fare unpaid')->exists()) {
            RiderPenalty::create(['rider_id' => $c->rider_id, 'ride_id' => $c->ride_id, 'amount' => $c->amount, 'reason' => 'InstaPay fare unpaid']);
        }
        $ride = Ride::find($c->ride_id);
        $msg = $data['outcome'] === 'paid' ? 'Support reviewed the InstaPay dispute: payment confirmed.' : 'Support reviewed the InstaPay dispute: payment was not received.';
        $this->notify($c->rider_id, 'instapay_resolved', $ride, $msg);
        $this->notify(Driver::where('id', $c->driver_id)->value('user_id'), 'instapay_resolved', $ride, $msg);

        return response()->json(['success' => true, 'data' => $this->adminPayload($c->fresh())]);
    }

    private function notify(?int $userId, string $type, ?Ride $ride, string $message): void
    {
        if ($userId && $ride) {
            Notification::create(['type' => $type, 'notifiable_type' => User::class, 'notifiable_id' => $userId, 'data' => ['ride_id' => $ride->id, 'message' => $message]]);
        }
    }

    private function payload(InstapayConfirmation $c): array
    {
        return [
            'ride_id' => $c->ride_id, 'status' => $c->status, 'amount' => (float) $c->amount, 'currency' => 'EGP',
            'payee_number' => $c->payee_number, 'rider_paid_at' => $c->rider_paid_at?->toIso8601String(),
            'captain_confirmed_at' => $c->captain_confirmed_at?->toIso8601String(), 'reference' => $c->reference,
            'has_proof' => (bool) $c->proof_path, 'disputed_by' => $c->disputed_by, 'dispute_reason' => $c->dispute_reason,
            'resolution_note' => $c->resolution_note,
        ];
    }

    private function adminPayload(InstapayConfirmation $c): array
    {
        $since = now()->subDays(30);

        return $this->payload($c) + [
            'id' => $c->id,
            'rider_id' => $c->rider_id, 'driver_id' => $c->driver_id,
            'proof_url' => $c->proof_path ? url("/api/v1/rides/{$c->ride_id}/instapay/proof") : null,
            'signals' => [
                'rider_disputes_30d' => InstapayConfirmation::where('rider_id', $c->rider_id)->where('disputed_by', 'rider')->where('disputed_at', '>=', $since)->count(),
                'captain_disputes_30d' => InstapayConfirmation::where('driver_id', $c->driver_id)->where('disputed_by', 'captain')->where('disputed_at', '>=', $since)->count(),
                'proof_reused' => $c->proof_hash ? InstapayConfirmation::where('proof_hash', $c->proof_hash)->where('id', '!=', $c->id)->exists() : false,
                'number_shared_with_other_captains' => Driver::where('payout_phone', $c->payee_number)->where('id', '!=', $c->driver_id)->count(),
                'number_changed_since_trip' => Driver::where('id', $c->driver_id)->value('payout_phone') !== $c->payee_number,
            ],
        ];
    }
}
