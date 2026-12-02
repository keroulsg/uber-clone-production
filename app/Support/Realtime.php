<?php

namespace App\Support;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fires a domain event whose broadcast must reach the phones right now.
 * The events use ShouldBroadcastNow, so the push happens inside the request instead of waiting for a queue worker.
 * If the websocket server is down the trip must still continue, so a failed push is logged and swallowed.
 */
class Realtime
{
    /** Runs after the surrounding database transaction commits, so a phone that refetches on the push sees the new state. */
    public static function emit(object $event): void
    {
        DB::afterCommit(fn () => self::fire($event));
    }

    private static function fire(object $event): void
    {
        try {
            event($event);
        } catch (BroadcastException $e) {
            self::failed($event, $e);
        } catch (Throwable $e) {
            // Pusher/Guzzle transport errors are not always wrapped in BroadcastException
            if (self::isTransport($e)) {
                self::failed($event, $e);

                return;
            }
            throw $e;
        }
    }

    private static function isTransport(Throwable $e): bool
    {
        return str_starts_with($e::class, 'Pusher\\') || str_starts_with($e::class, 'GuzzleHttp\\');
    }

    private static function failed(object $event, Throwable $e): void
    {
        Log::channel('single')->warning('Realtime push failed: '.class_basename($event).' - '.$e->getMessage());
    }
}
