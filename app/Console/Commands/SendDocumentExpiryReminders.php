<?php

namespace App\Console\Commands;

use App\Models\Driver;
use App\Models\Notification;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;

/** Reminds captains 30, 7 and 1 days before a document expires, and once when it has expired. Each notice is sent once. */
class SendDocumentExpiryReminders extends Command
{
    protected $signature = 'drivers:expiry-reminders';

    protected $description = 'Notify captains about expiring licence, registration and insurance';

    private const DOCS = [
        'license_expires_at' => 'driving licence',
        'vehicle_registration_expires_at' => 'car registration',
        'insurance_expires_at' => 'insurance',
    ];

    public function handle(): int
    {
        $sent = 0;
        $today = now('Africa/Cairo')->startOfDay();
        Driver::where(function ($q) {
            foreach (array_keys(self::DOCS) as $c) {
                $q->orWhereNotNull($c);
            }
        })->get()->each(function (Driver $d) use ($today, &$sent) {
            $notices = $d->expiry_notices ?? [];
            foreach (self::DOCS as $col => $label) {
                if (! $d->{$col}) {
                    continue;
                }
                $days = (int) round($today->diffInDays(Carbon::parse($d->{$col}->toDateString(), 'Africa/Cairo')->startOfDay(), false));
                $stage = $days < 0 ? 'expired' : ($days <= 1 ? '1' : ($days <= 7 ? '7' : ($days <= 30 ? '30' : null)));
                if ($stage === null) {
                    continue;
                }
                $key = "{$col}:{$d->{$col}->toDateString()}:{$stage}";
                if (in_array($key, $notices, true)) {
                    continue;
                }
                $msg = $stage === 'expired'
                    ? "Your {$label} has expired. Upload the renewed document so you can keep driving."
                    : "Your {$label} expires in {$days} day(s). Renew it and upload the new document.";
                Notification::create([
                    'type' => 'document_expiry', 'notifiable_type' => User::class, 'notifiable_id' => $d->user_id,
                    'data' => ['message' => $msg, 'document' => $col, 'expires_at' => $d->{$col}->toDateString(), 'days_left' => $days],
                ]);
                $notices[] = $key;
                $sent++;
            }
            $d->forceFill(['expiry_notices' => array_values($notices)])->save();
        });
        $this->info("Sent {$sent} document reminder(s).");

        return self::SUCCESS;
    }
}
