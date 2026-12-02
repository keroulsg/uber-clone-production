<?php

namespace App\Jobs;

use App\Models\EmergencyContact;
use App\Models\SosAlert;
use App\Services\Otp\OtpService;
use App\Services\TripShareService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** Texts a person's emergency contacts the live trip link. Records how many went out and why not. */
class NotifySosContacts implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public int $alertId)
    {
        $this->onQueue(config('dispatch.queue', 'dispatch'));
    }

    public function handle(OtpService $otp, TripShareService $shares): void
    {
        $alert = SosAlert::with('user')->find($this->alertId);
        if (!$alert) {
            return;
        }

        $contacts = EmergencyContact::where('user_id', $alert->user_id)->get();
        $link = $alert->share_token ? $shares->url($alert->share_token) : null;
        $maps = sprintf('https://maps.google.com/?q=%s,%s', $alert->latitude, $alert->longitude);
        $text = "{$alert->user->name} pressed the emergency button in a ride. Location: {$maps}" . ($link ? " Live trip: {$link}" : '');

        $sent = 0;
        $error = null;
        foreach ($contacts as $c) {
            try {
                $otp->sender('phone')->send('phone', OtpService::normalizePhone($c->phone), $text);
                $sent++;
            } catch (\Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 250);
                Log::error('SOS contact SMS failed', ['alert_id' => $alert->id, 'error' => $e->getMessage()]);
            }
        }

        $alert->update(['contacts_total' => $contacts->count(), 'contacts_notified' => $sent, 'notify_error' => $error]);
    }
}
