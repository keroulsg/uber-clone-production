<?php

namespace App\Console\Commands;

use App\Enums\RideStatus;
use App\Events\RideRequested;
use App\Jobs\DispatchRide;
use App\Models\Ride;
use App\Models\RideStatusHistory;
use App\Services\RideService;
use App\Support\Realtime;
use Illuminate\Console\Command;

class ReleaseScheduledRides extends Command
{
    protected $signature = 'rides:release-scheduled';

    protected $description = 'Start the driver search for scheduled rides whose pickup time is near';

    public function handle(): int
    {
        $due = now()->addMinutes((int) config('scheduling.dispatch_lead_minutes', 10));
        $released = 0;

        Ride::where('status', RideStatus::Scheduled)->where('scheduled_at', '<=', $due)->orderBy('scheduled_at')->limit(200)->pluck('id')
            ->each(function ($id) use (&$released) {
                // Compare-and-set so two overlapping runs cannot release the same ride twice
                $n = Ride::where('id', $id)->where('status', RideStatus::Scheduled)
                    ->update(['status' => RideStatus::SearchingDriver, 'dispatch_started_at' => now()]);
                if (! $n) {
                    return;
                }
                RideStatusHistory::create(['ride_id' => $id, 'status' => RideStatus::SearchingDriver->value, 'created_at' => now()]);
                $ride = Ride::find($id);
                if (config('queue.default') === 'sync') {
                    app(RideService::class)->dispatchRide($ride);
                } else {
                    DispatchRide::dispatch($id);
                }
                Realtime::emit(new RideRequested($ride));
                $released++;
            });

        $this->info("Released {$released} scheduled ride(s).");

        return self::SUCCESS;
    }
}
