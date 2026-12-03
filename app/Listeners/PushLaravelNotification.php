<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\PushService;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Str;

/** Ride notifications sent through Laravel's database channel also go to the phone. */
class PushLaravelNotification
{
    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notifiable instanceof User || ! method_exists($event->notification, 'toArray')) {
            return;
        }
        $d = $event->notification->toArray($event->notifiable);
        $type = Str::snake(str_replace('Notification', '', class_basename($event->notification)));
        $userId = $event->notifiable->id;
        app(PushService::class)->afterResponse(
            $userId, (string) ($d['title'] ?? 'Go'), (string) ($d['message'] ?? ''),
            array_filter(['type' => $type, 'ride_id' => $d['ride_id'] ?? null], fn ($v) => $v !== null),
            in_array($type, config('push.high_priority_types', []), true),
        );
    }
}
