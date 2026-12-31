<?php

use App\Http\Controllers\Api\Admin\AdminController;
use App\Http\Controllers\Api\Admin\AdminDriverController;
use App\Http\Controllers\Api\Admin\AdminFeatureController;
use App\Http\Controllers\Api\Admin\AdminIntercityRouteController;
use App\Http\Controllers\Api\Admin\AdminLoyaltyController;
use App\Http\Controllers\Api\Admin\AdminPromoCodeController;
use App\Http\Controllers\Api\Admin\AdminRiderController;
use App\Http\Controllers\Api\Admin\AdminRiderCreditController;
use App\Http\Controllers\Api\Admin\AdminSafetyController;
use App\Http\Controllers\Api\Admin\AdminServiceAreaController;
use App\Http\Controllers\Api\Admin\AdminVehicleController;
use App\Http\Controllers\Api\Admin\AdminWomenModeController;
use App\Http\Controllers\Api\Auth\AuthController;
use App\Http\Controllers\Api\CallController;
use App\Http\Controllers\Api\CancellationReasonController;
use App\Http\Controllers\Api\Chat\ChatController;
use App\Http\Controllers\Api\ComplianceController;
use App\Http\Controllers\Api\DeviceTokenController;
use App\Http\Controllers\Api\Driver\DriverController;
use App\Http\Controllers\Api\HexController;
use App\Http\Controllers\Api\InstaPayController;
use App\Http\Controllers\Api\IntercityRouteController;
use App\Http\Controllers\Api\IntercityTripController;
use App\Http\Controllers\Api\LoyaltyController;
use App\Http\Controllers\Api\Notification\NotificationController;
use App\Http\Controllers\Api\Payment\PaymentController;
use App\Http\Controllers\Api\PlacesController;
use App\Http\Controllers\Api\Rating\RatingController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\Report\ReportController;
use App\Http\Controllers\Api\Ride\DriverRideController;
use App\Http\Controllers\Api\Ride\RecurringRideController;
use App\Http\Controllers\Api\Ride\RideBidController;
use App\Http\Controllers\Api\Ride\RideController;
use App\Http\Controllers\Api\SafetyController;
use App\Http\Controllers\Api\SavedPlaceController;
use App\Http\Controllers\Api\Settlement\AdminSettlementController;
use App\Http\Controllers\Api\Settlement\DriverSettlementController;
use App\Http\Controllers\Api\Support\TicketController;
use App\Http\Controllers\Api\TourController;
use App\Http\Controllers\Api\Vehicle\VehicleController;
use App\Models\Setting;
use App\Services\CallService;
use App\Services\ChildRideService;
use App\Services\LedgerPostingService;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // Public routes (rate-limited)
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1,register');
    Route::post('auth/login', [AuthController::class, 'login'])->name('login')->middleware('throttle:10,1,login');
    Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:3,1,forgot-password');
    Route::post('auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1,reset-password');
    Route::post('auth/send-otp', [AuthController::class, 'sendOtp'])->middleware('throttle:5,1,send-otp');
    Route::post('auth/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1,verify-otp');

    // Vehicle types (public)
    Route::get('vehicle-types', [VehicleController::class, 'types']);

    // Public config
    Route::get('config', function () {
        $currency = Setting::where('key', 'default_currency')->first()?->value ?? 'USD';
        $locale = Setting::where('key', 'currency_locale')->first()?->value ?? 'en-US';

        return response()->json([
            'success' => true,
            'data' => [
                'default_currency' => $currency,
                'currency_locale' => $locale,
                // Switches the apps must respect: hide the child-ride option and the call button when false.
                'features' => [
                    'child_rides' => app(ChildRideService::class)->enabled(),
                    'in_app_calls' => app(CallService::class)->enabled(),
                    // Women's mode can be switched off from the panel; the apps hide the option when it is.
                    'women_mode' => (bool) (Setting::where('key', 'women_mode_enabled')->value('value') ?? true),
                    // Whether the captain is asked for a selfie at all. Off by the owner's
                    // decision: a captain works without being photographed. The app hides
                    // the card when this is false; the screen stays in the app for later.
                    'selfie' => app(\App\Services\DriverSelfieService::class)->required(),
                ],
            ],
        ]);
    });

    // Live trip link for contacts (public, token only)
    Route::get('trip-share/{token}', [SafetyController::class, 'publicView'])->middleware('throttle:30,1,trip-share');

    // Cancellation reasons (public — needed for both rider and driver before cancel)
    Route::get('cancellation-reasons', [CancellationReasonController::class, 'index']);

    // Captain selfie photo, reachable only through the short-lived signed link the admin panel builds.
    Route::get('safety/selfie/{driverId}', [AdminSafetyController::class, 'selfieImage'])
        ->name('safety.selfie')
        ->middleware('signed');

    // Authenticated routes
    Route::middleware(['auth:sanctum', 'throttle:200,1,api', 'not_suspended'])->group(function () {

        // Secure Driver documents streaming route (authenticated, signed, verified admin or owner driver check)
        Route::get('driver/{driverId}/documents/{type}', [DriverController::class, 'downloadDocument'])
            ->name('driver.document')
            ->middleware('signed');

        // Auth
        Route::prefix('auth')->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('user', [AuthController::class, 'user']);
            Route::post('profile', [AuthController::class, 'updateProfile']);
            Route::post('change-password', [AuthController::class, 'changePassword']);
            Route::get('settings', [AuthController::class, 'getSettings']);
            Route::post('settings', [AuthController::class, 'updateSettings']);
            Route::post('avatar', [AuthController::class, 'uploadAvatar']);
            Route::delete('avatar', [AuthController::class, 'deleteAvatar']);
        });

        // InstaPay: rider and captain confirm the direct payment; disputes go to the admin queue
        Route::get('rides/{id}/instapay', [InstaPayController::class, 'show']);
        Route::post('rides/{id}/instapay/paid', [InstaPayController::class, 'paid'])->middleware('throttle:10,1,instapay');
        Route::post('rides/{id}/instapay/received', [InstaPayController::class, 'received'])->middleware('throttle:10,1,instapay');
        Route::post('rides/{id}/instapay/dispute', [InstaPayController::class, 'dispute'])->middleware('throttle:5,1,instapay-dispute');
        Route::get('rides/{id}/instapay/proof', [InstaPayController::class, 'proof']);

        // Loyalty (rider and captain) and captain trip bonuses
        Route::get('loyalty/me', [LoyaltyController::class, 'rider']);
        Route::get('loyalty/history', [LoyaltyController::class, 'history']);
        Route::get('driver/loyalty', [LoyaltyController::class, 'captain'])->middleware('role_or_profile:driver,App\Models\Driver');
        Route::get('driver/bonuses/progress', [LoyaltyController::class, 'bonusProgress'])->middleware('role_or_profile:driver,App\Models\Driver');
        Route::get('driver/bonuses/history', [LoyaltyController::class, 'bonusHistory'])->middleware('role_or_profile:driver,App\Models\Driver');

        Route::get('referrals/me', [ReferralController::class, 'me']);

        // Safety: emergency contacts, trip sharing, SOS
        Route::get('emergency-contacts', [SafetyController::class, 'contacts']);
        Route::post('emergency-contacts', [SafetyController::class, 'addContact']);
        Route::delete('emergency-contacts/{id}', [SafetyController::class, 'deleteContact']);
        Route::post('trips/{rideId}/share', [SafetyController::class, 'share']);
        Route::delete('trips/{rideId}/share', [SafetyController::class, 'revokeShare']);
        Route::post('sos', [SafetyController::class, 'sos'])->middleware('throttle:10,1,sos');
        Route::get('sos/me', [SafetyController::class, 'mySos']);

        // Intercity routes and driver opt-in
        Route::get('intercity/routes', [IntercityRouteController::class, 'index']);
        Route::post('intercity/estimate', [IntercityRouteController::class, 'estimate'])->middleware('throttle:30,1,intercity-estimate');
        Route::get('intercity/destinations', [IntercityRouteController::class, 'destinations']);
        Route::post('driver/intercity', [IntercityRouteController::class, 'driverOptIn']);

        // Hex surge (captain overlay, rider indicator), intercity departures, tour packages
        Route::get('surge/hexes', [HexController::class, 'overlay']);
        Route::get('surge/at', [HexController::class, 'at']);
        Route::get('intercity/trips', [IntercityTripController::class, 'index']);
        Route::get('tours/packages', [TourController::class, 'packages']);
        Route::post('intercity/trips/{id}/book', [IntercityTripController::class, 'book'])->middleware('role_or_profile:rider,App\Models\Rider')->middleware(['throttle:20,1,intercity-book', 'idempotent']);
        Route::get('intercity/bookings', [IntercityTripController::class, 'myBookings'])->middleware('role_or_profile:rider,App\Models\Rider');
        Route::post('intercity/bookings/{id}/cancel', [IntercityTripController::class, 'cancelBooking'])->middleware('role_or_profile:rider,App\Models\Rider');
        Route::post('tours/bookings', [TourController::class, 'book'])->middleware('role_or_profile:rider,App\Models\Rider');
        Route::get('tours/bookings', [TourController::class, 'mine'])->middleware('role_or_profile:rider,App\Models\Rider');
        Route::post('tours/bookings/{id}/cancel', [TourController::class, 'cancel'])->middleware('role_or_profile:rider,App\Models\Rider');

        Route::get('penalties/me', [ComplianceController::class, 'myPenalties']);

        // Push device tokens (registry only, no sender yet)
        Route::post('devices', [DeviceTokenController::class, 'store']);
        Route::delete('devices', [DeviceTokenController::class, 'destroy']);

        // Fare estimate (available to all authenticated users)
        Route::post('rides/estimate-all', [RideController::class, 'estimateAll'])->middleware('throttle:30,1,estimate-all');
        Route::get('rides/nearby-drivers', [RideController::class, 'nearbyDrivers'])->middleware('throttle:60,1,nearby-drivers');
        Route::post('rides/estimate-fare', [RideController::class, 'estimateFare'])->middleware('throttle:30,1,estimate-fare');

        // Recent completed ride pending rating (rider or driver)
        Route::get('rides/recent-completed-pending-rating', [RideController::class, 'recentCompletedPendingRating']);
        Route::post('rides/{ride}/dismiss-completed', [RideController::class, 'dismissCompleted']);

        // Rides (rider only via role or rider profile)
        Route::prefix('rides')->middleware('role_or_profile:rider,App\Models\Rider')->group(function () {
            Route::get('/', [RideController::class, 'index']);
            Route::post('/', [RideController::class, 'store'])->middleware(['throttle:5,1,book-ride', 'idempotent']);
            Route::get('current', [RideController::class, 'current']);
            Route::get('scheduled', [RideController::class, 'scheduled']);
            Route::get('women-mode/availability', [RideController::class, 'womenModeAvailability']);
            Route::post('promo/validate', [RideController::class, 'validatePromo'])->middleware('throttle:20,1,promo-validate');
            Route::get('{id}/receipt', [RideController::class, 'receipt']);
            Route::get('track-driver/{driverId}', [RideController::class, 'trackDriver']);
            Route::get('{id}', [RideController::class, 'show']);
            Route::post('{id}/cancel', [RideController::class, 'cancel'])->middleware('idempotent');
            Route::post('{id}/accept-any-driver', [RideController::class, 'acceptAnyDriver']);
            Route::post('{id}/gender-consent', [RideController::class, 'genderConsent']);
            Route::post('{id}/stop-decision', [RideController::class, 'stopDecision']);
            Route::post('{id}/call', [CallController::class, 'start'])->middleware('throttle:10,1,ride-call');
            Route::get('{id}/bids', [RideBidController::class, 'index']);
            Route::post('{id}/bids/{bidId}/select', [RideBidController::class, 'select'])->middleware('idempotent');
            Route::post('{id}/bids/{bidId}/reject', [RideBidController::class, 'reject']);
        });

        Route::get('recurring-rides', [RecurringRideController::class, 'index']);
        Route::post('recurring-rides', [RecurringRideController::class, 'store'])->middleware('role_or_profile:rider,App\Models\Rider');
        Route::delete('recurring-rides/{id}', [RecurringRideController::class, 'destroy']);

        // Place search (autocomplete) and reverse geocoding
        Route::get('places/search', [PlacesController::class, 'search'])->middleware('throttle:60,1,places');
        Route::get('places/reverse', [PlacesController::class, 'reverse'])->middleware('throttle:30,1,places-reverse');

        // Saved Places
        Route::prefix('saved-places')->group(function () {
            Route::get('/', [SavedPlaceController::class, 'index']);
            Route::post('/', [SavedPlaceController::class, 'store']);
            Route::get('{id}', [SavedPlaceController::class, 'show']);
            Route::put('{id}', [SavedPlaceController::class, 'update']);
            Route::delete('{id}', [SavedPlaceController::class, 'destroy']);
        });

        // Driver Rides
        Route::prefix('driver/rides')->middleware('role_or_profile:driver,App\Models\Driver')->group(function () {
            Route::get('pending', [DriverRideController::class, 'pending']);
            Route::post('{rideId}/accept', [DriverRideController::class, 'accept']);
            Route::post('{rideId}/pickup-code', [DriverRideController::class, 'pickupCode']);
            Route::post('{rideId}/dropoff-code', [DriverRideController::class, 'dropoffCode']);
            Route::post('{rideId}/request-stop', [DriverRideController::class, 'requestStop']);
            Route::post('{rideId}/stationary-ack', [DriverRideController::class, 'stationaryAck'])->middleware('throttle:20,1,ride-stationary-ack');
            Route::post('{rideId}/call', [CallController::class, 'start'])->middleware('throttle:10,1,ride-call');
            Route::post('{rideId}/reject', [DriverRideController::class, 'reject']);
            Route::post('{rideId}/bid', [DriverRideController::class, 'bid']);
            Route::post('{rideId}/start', [DriverRideController::class, 'start']);
            Route::post('{rideId}/arrived', [DriverRideController::class, 'arrived']);
            Route::get('{rideId}/summary', [DriverRideController::class, 'summary']);
            Route::post('{rideId}/complete', [DriverRideController::class, 'complete'])->middleware('idempotent');
            Route::get('current', [DriverRideController::class, 'current']);
            Route::get('history', [DriverRideController::class, 'history']);
        });

        // In-app voice call signaling (rider or captain on the ride)
        Route::prefix('calls')->group(function () {
            Route::get('{id}', [CallController::class, 'show']);
            Route::post('{id}/offer', [CallController::class, 'offer'])->middleware('throttle:60,1,call-signal');
            Route::post('{id}/answer', [CallController::class, 'answer'])->middleware('throttle:60,1,call-signal');
            Route::post('{id}/candidate', [CallController::class, 'candidate'])->middleware('throttle:120,1,call-ice');
            Route::post('{id}/end', [CallController::class, 'end']);
        });

        // Driver
        Route::prefix('driver')->middleware('role_or_profile:driver,App\Models\Driver')->group(function () {
            Route::post('intercity-trips', [IntercityTripController::class, 'driverCreate']);
            Route::get('intercity-trips', [IntercityTripController::class, 'driverIndex']);
            Route::post('intercity-trips/{id}/cancel', [IntercityTripController::class, 'driverCancel']);
            Route::post('intercity-trips/{id}/complete', [IntercityTripController::class, 'driverComplete']);
            Route::get('tour-bookings', [TourController::class, 'driverMine']);
            Route::get('documents/expiry', [ComplianceController::class, 'myExpiry']);
            Route::post('documents/expiry', [ComplianceController::class, 'setExpiry']);
            Route::get('profile', [DriverController::class, 'show']);
            Route::post('profile', [DriverController::class, 'update']);
            Route::post('toggle-online', [DriverController::class, 'toggleOnlineStatus']);
            Route::post('location', [DriverController::class, 'updateLocation'])->middleware('throttle:60,1,driver-location');
            Route::get('earnings', [DriverController::class, 'earnings']);
            Route::get('performance', [DriverController::class, 'performance']);
            Route::get('ride-history', [DriverController::class, 'rideHistory']);
            Route::get('nearby', [DriverController::class, 'nearby']);
            Route::post('documents', [DriverController::class, 'uploadDocument']);
            Route::get('selfie-status', [DriverController::class, 'selfieStatus']);
            Route::post('selfie', [DriverController::class, 'submitSelfie']);
            Route::post('submit-verification', [DriverController::class, 'submitVerification']);
            Route::get('payout', [DriverController::class, 'payout']);
            Route::post('payout', [DriverController::class, 'updatePayout']);
            Route::get('wallet', [DriverController::class, 'wallet']);
            Route::get('debt', [DriverController::class, 'debtStatus']);

            // Driver Settlements
            Route::get('settlements', [DriverSettlementController::class, 'index']);
            Route::post('settlements', [DriverSettlementController::class, 'store'])->middleware('idempotent');

            // Driver Vehicles
            Route::prefix('vehicles')->group(function () {
                Route::get('/', [VehicleController::class, 'index']);
                Route::post('/', [VehicleController::class, 'store']);
                Route::get('{id}', [VehicleController::class, 'show']);
                Route::put('{id}', [VehicleController::class, 'update']);
                Route::post('{id}/documents', [VehicleController::class, 'uploadDocument']);
            });
        });

        // Payments (authenticated, role-agnostic — scoped by user context)
        Route::prefix('payments')->group(function () {
            // What the rider app may show on the payment sheet (cash, InstaPay, and later wallet/card)
            Route::get('methods', [PaymentController::class, 'methods']);
            Route::get('/', [PaymentController::class, 'index']);
            Route::get('wallet', [PaymentController::class, 'wallet']);
            Route::post('wallet/fund', [PaymentController::class, 'addFunds'])->middleware('throttle:10,1,wallet-fund');
            Route::get('transactions', [PaymentController::class, 'transactions']);
            Route::get('{id}', [PaymentController::class, 'show']);
        });

        // Ratings
        Route::prefix('ratings')->group(function () {
            Route::post('driver', [RatingController::class, 'rateDriver']);
            Route::post('rider', [RatingController::class, 'rateRider']);
            Route::get('driver/me', [RatingController::class, 'myDriverRatings']);
            Route::get('rider/me', [RatingController::class, 'myRiderRatings']);
            Route::get('driver/{driverId}', [RatingController::class, 'driverRatings']);
            Route::get('rider/{riderId}', [RatingController::class, 'riderRatings']);
        });

        // Notifications
        Route::prefix('notifications')->group(function () {
            Route::get('/', [NotificationController::class, 'index']);
            Route::post('{id}/read', [NotificationController::class, 'markAsRead']);
            Route::post('read-all', [NotificationController::class, 'markAllAsRead']);
            Route::get('unread-count', [NotificationController::class, 'unreadCount']);
        });

        // Support Tickets
        Route::prefix('tickets')->group(function () {
            Route::get('/', [TicketController::class, 'index']);
            Route::post('/', [TicketController::class, 'store']);
            Route::get('{id}', [TicketController::class, 'show']);
            Route::post('{ticketId}/messages', [TicketController::class, 'addMessage'])->middleware('throttle:15,1,ticket-message');
            Route::post('{id}/close', [TicketController::class, 'close']);
        });

        // Chat (ride-scoped)
        Route::prefix('rides/{rideId}/chat')->group(function () {
            Route::get('/', [ChatController::class, 'index']);
            Route::post('/', [ChatController::class, 'store'])->middleware('throttle:30,1,chat-message');
        });

        // Reports (admin only)
        Route::prefix('reports')->middleware('admin')->group(function () {
            Route::get('daily', [ReportController::class, 'daily']);
            Route::get('weekly', [ReportController::class, 'weekly']);
            Route::get('monthly', [ReportController::class, 'monthly']);
            Route::get('custom', [ReportController::class, 'custom']);
            Route::get('revenue', [ReportController::class, 'revenue']);
            Route::get('charts', [ReportController::class, 'charts']);
            Route::get('rides', [ReportController::class, 'rides']);
            Route::get('drivers', [ReportController::class, 'drivers']);
            Route::get('users', [ReportController::class, 'users']);
            Route::get('export', [ReportController::class, 'export']);
        });

        // Admin
        Route::prefix('admin')->middleware('admin')->group(function () {
            Route::get('dashboard', [AdminController::class, 'dashboard']);
            Route::get('stats', [AdminController::class, 'stats']);
            Route::get('charts', [AdminController::class, 'charts']);
            Route::get('activities', [AdminController::class, 'recentActivities']);
            Route::get('settings', [AdminController::class, 'settings']);
            Route::post('settings', [AdminController::class, 'updateSetting']);
            Route::get('features', [AdminFeatureController::class, 'index']);
            Route::post('features/{code}', [AdminFeatureController::class, 'update']);
            Route::get('reports/export-csv', [AdminController::class, 'reportsExportCsv']);
            Route::get('reports/export-pdf', [AdminController::class, 'reportsExportPdf']);
            Route::get('audit-logs', [AdminController::class, 'auditLogs']);
            Route::get('users', [AdminController::class, 'users']);
            Route::get('rides', [AdminController::class, 'rides']);
            Route::get('rides/{id}', [AdminController::class, 'rideDetail']);
            Route::get('payments', [AdminController::class, 'payments']);
            Route::get('payments/{id}', [AdminController::class, 'paymentDetail']);
            Route::get('settlements', [AdminSettlementController::class, 'index']);
            Route::get('settlements/{id}', [AdminSettlementController::class, 'show']);
            Route::post('settlements/{id}/approve', [AdminSettlementController::class, 'approve'])->middleware('idempotent');
            Route::post('settlements/{id}/reject', [AdminSettlementController::class, 'reject']);
            Route::get('support-tickets', [AdminController::class, 'supportTickets']);
            Route::get('users/{id}/ban-history', [AdminController::class, 'banHistory']);

            // Live drivers
            Route::get('live-drivers', [AdminController::class, 'liveDrivers']);
            Route::get('surge-data', [AdminController::class, 'surgeData']);

            // Drivers
            Route::get('drivers', [AdminDriverController::class, 'index']);
            Route::post('drivers', [AdminDriverController::class, 'store']);
            Route::get('drivers/{id}', [AdminDriverController::class, 'show']);
            Route::put('drivers/{id}', [AdminDriverController::class, 'update']);
            Route::post('drivers/{id}/approve', [AdminDriverController::class, 'approve']);
            Route::post('drivers/{id}/reject', [AdminDriverController::class, 'reject']);
            Route::post('drivers/{id}/suspend', [AdminDriverController::class, 'suspend']);
            Route::post('drivers/{id}/reactivate', [AdminDriverController::class, 'reactivate']);
            Route::post('drivers/{id}/block', [AdminDriverController::class, 'block']);
            Route::post('drivers/{id}/unblock', [AdminDriverController::class, 'unblock']);
            Route::get('drivers/{id}/warnings', [AdminDriverController::class, 'warnings']);
            Route::post('drivers/{id}/warnings', [AdminDriverController::class, 'storeWarning']);
            Route::get('drivers/{id}/penalties', [AdminDriverController::class, 'penalties']);
            Route::post('drivers/{id}/penalties', [AdminDriverController::class, 'storePenalty']);
            Route::get('drivers/{id}/rides', [AdminDriverController::class, 'rides']);
            Route::get('drivers/{id}/payments', [AdminDriverController::class, 'payments']);
            Route::get('drivers/{id}/settlements', [AdminSettlementController::class, 'driverSettlements']);
            Route::post('drivers/{id}/women-mode', [AdminDriverController::class, 'womenMode']);
            Route::get('women-mode/stats', [AdminWomenModeController::class, 'stats']);
            Route::get('child-rides', [AdminWomenModeController::class, 'childRides']);
            Route::get('selfie-checks', [AdminSafetyController::class, 'selfieChecks']);
            Route::post('drivers/{id}/selfie/review', [AdminSafetyController::class, 'reviewSelfie']);
            Route::get('call-sessions', [AdminSafetyController::class, 'callSessions']);
            Route::get('safety-alerts', [AdminSafetyController::class, 'safetyAlerts']);
            Route::get('switches', [AdminSafetyController::class, 'switchState']);
            Route::post('switches', [AdminSafetyController::class, 'switches']);

            // Riders
            Route::get('riders', [AdminRiderController::class, 'index']);
            Route::get('riders/{id}', [AdminRiderController::class, 'show']);
            Route::post('riders/{id}/suspend', [AdminRiderController::class, 'suspend']);
            Route::post('riders/{id}/reactivate', [AdminRiderController::class, 'reactivate']);
            Route::post('riders/{id}/block', [AdminRiderController::class, 'block']);
            Route::post('riders/{id}/unblock', [AdminRiderController::class, 'unblock']);
            Route::get('riders/{id}/rides', [AdminRiderController::class, 'rides']);
            Route::get('riders/{id}/payments', [AdminRiderController::class, 'payments']);

            // Vehicles
            Route::get('vehicles', [AdminVehicleController::class, 'index']);
            Route::get('vehicles/{id}', [AdminVehicleController::class, 'show']);
            Route::post('vehicles/{id}/approve', [AdminVehicleController::class, 'approve']);
            Route::post('vehicles/{id}/reject', [AdminVehicleController::class, 'reject']);
            Route::post('vehicles/{id}/suspend', [AdminVehicleController::class, 'suspend']);

            // Promo Codes
            Route::get('promo-codes', [AdminPromoCodeController::class, 'index']);
            Route::post('promo-codes', [AdminPromoCodeController::class, 'store']);
            Route::get('promo-codes/{id}', [AdminPromoCodeController::class, 'show']);
            Route::put('promo-codes/{id}', [AdminPromoCodeController::class, 'update']);
            Route::delete('promo-codes/{id}', [AdminPromoCodeController::class, 'destroy']);

            Route::get('referrals', [ReferralController::class, 'adminIndex']);
            Route::post('referrals/{id}/reward', [ReferralController::class, 'adminReward']);

            // SOS alerts
            Route::get('sos', [SafetyController::class, 'adminIndex']);
            Route::post('sos/{id}/acknowledge', [SafetyController::class, 'adminAcknowledge']);
            Route::post('sos/{id}/resolve', [SafetyController::class, 'adminResolve']);

            // Intercity routes (fixed price per route)
            Route::get('intercity-routes', [AdminIntercityRouteController::class, 'index']);
            Route::post('intercity-routes', [AdminIntercityRouteController::class, 'store']);
            Route::put('intercity-routes/{id}', [AdminIntercityRouteController::class, 'update']);
            Route::delete('intercity-routes/{id}', [AdminIntercityRouteController::class, 'destroy']);

            Route::get('rider-penalties', [ComplianceController::class, 'adminPenalties']);
            // The platform's half of cancellation fees, and the owner's gift action
            Route::get('cancellation-fees', [AdminRiderCreditController::class, 'index']);
            Route::post('rider-credits', [AdminRiderCreditController::class, 'store']);
            Route::get('rider-credits/{userId}', [AdminRiderCreditController::class, 'riderCredits']);
            Route::post('rider-penalties/{id}/settle', [ComplianceController::class, 'adminSettlePenalty']);
            Route::get('driver-documents/expiring', [ComplianceController::class, 'adminExpiring']);
            // Hex zones and tourism packages
            Route::get('hex-zones', [HexController::class, 'adminZones']);
            Route::get('loyalty/config', [AdminLoyaltyController::class, 'config']);
            Route::put('loyalty/config', [AdminLoyaltyController::class, 'updateConfig']);
            Route::get('bonus-rules', [AdminLoyaltyController::class, 'rules']);
            Route::post('bonus-rules', [AdminLoyaltyController::class, 'storeRule']);
            Route::put('bonus-rules/{id}', [AdminLoyaltyController::class, 'updateRule']);
            Route::delete('bonus-rules/{id}', [AdminLoyaltyController::class, 'deleteRule']);
            Route::get('bonus-awards', [AdminLoyaltyController::class, 'awards']);
            Route::get('instapay-disputes', [InstaPayController::class, 'adminIndex']);
            Route::get('instapay-disputes/{id}', [InstaPayController::class, 'adminShow']);
            Route::post('instapay-disputes/{id}/resolve', [InstaPayController::class, 'adminResolve']);
            Route::post('hex-zones/override', [HexController::class, 'adminOverride']);
            Route::delete('hex-zones/{cell}', [HexController::class, 'adminClear']);
            Route::get('tour-packages', [TourController::class, 'adminPackages']);
            Route::post('tour-packages', [TourController::class, 'adminStore']);
            Route::put('tour-packages/{id}', [TourController::class, 'adminUpdate']);
            Route::get('tour-bookings', [TourController::class, 'adminBookings']);
            Route::post('tour-bookings/{id}/assign', [TourController::class, 'adminAssign']);
            Route::post('tour-bookings/{id}/complete', [TourController::class, 'adminComplete']);
            Route::get('ledger/trial-balance', function () {
                return response()->json(['success' => true, 'data' => app(LedgerPostingService::class)->trialBalance()]);
            });

            // Service Areas
            Route::get('service-areas', [AdminServiceAreaController::class, 'index']);
            Route::post('service-areas', [AdminServiceAreaController::class, 'store']);
            Route::get('service-areas/{id}', [AdminServiceAreaController::class, 'show']);
            Route::put('service-areas/{id}', [AdminServiceAreaController::class, 'update']);
            Route::delete('service-areas/{id}', [AdminServiceAreaController::class, 'destroy']);
        });
    });
});
