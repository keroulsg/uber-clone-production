<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PushService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Send a real push to every phone a user has registered, and say what the provider answered.
 *
 * With PUSH_DRIVER=log it only prints what would be sent, so the command is safe in development.
 * With PUSH_DRIVER=fcm it goes to Google: a wrong service-account key or project id shows up here
 * instead of in a ride that silently never rings.
 */
class PushTest extends Command
{
    protected $signature = 'push:test {user : User id or email} {--title=Go} {--body=Test notification}';

    protected $description = 'Send a test push to a user\'s registered devices';

    public function handle(PushService $push): int
    {
        $needle = (string) $this->argument('user');
        $user = User::where('email', $needle)->orWhere('id', (int) $needle)->first();
        if (! $user) {
            $this->error("No user matches {$needle}");

            return self::FAILURE;
        }

        $tokens = DB::table('device_tokens')->where('user_id', $user->id)->pluck('token')->all();
        if (! $tokens) {
            $this->error("{$user->email} has no registered device. The app registers one at POST /api/v1/devices after it gets a Firebase token.");

            return self::FAILURE;
        }

        $driver = (string) config('push.driver');
        $this->line("Driver: {$driver}   project: ".(config('push.fcm.project_id') ?: 'not set'));
        $this->line('Devices: '.count($tokens));

        if ($driver !== 'fcm') {
            $this->warn('PUSH_DRIVER is not fcm: nothing leaves this machine. What would be sent:');
            $this->line('  title: '.$this->option('title'));
            $this->line('  body:  '.$this->option('body'));

            return self::SUCCESS;
        }

        if (! config('push.fcm.credentials') || ! is_file((string) config('push.fcm.credentials'))) {
            $this->error('FCM_CREDENTIALS does not point at a readable service-account JSON file.');

            return self::FAILURE;
        }

        $push->toUser((int) $user->id, (string) $this->option('title'), (string) $this->option('body'), ['type' => 'test']);

        $this->info('Sent. A rejected token is dropped from device_tokens; check storage/logs for the provider answer.');

        return self::SUCCESS;
    }
}
