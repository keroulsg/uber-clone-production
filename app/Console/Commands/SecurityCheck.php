<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Payments\PaymentGatewayRegistry;
use App\Services\Payments\PaymentMethods;
use App\Services\Settings\PlatformSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class SecurityCheck extends Command
{
    protected $signature = 'security:check';

    protected $description = 'Check the environment against the production hardening list. Exits 1 when something must be fixed.';

    public function handle(): int
    {
        $prod = app()->environment('production');
        $checks = [
            ['APP_ENV is production', $prod, true],
            ['APP_DEBUG is off', ! config('app.debug'), true],
            ['APP_KEY is set', (bool) config('app.key'), true],
            ['APP_URL uses https', str_starts_with((string) config('app.url'), 'https://'), $prod],
            ['CORS is not open to every origin', ! in_array('*', (array) config('cors.allowed_origins'), true), $prod],
            ['TRUSTED_PROXIES is set (client IPs and https are detected correctly)', (bool) config('security.trusted_proxies'), $prod],
            ['OTP driver is a real provider (not log)', config('otp.driver') !== 'log', $prod],
            ['Queue is not sync', config('queue.default') !== 'sync', $prod],
            ['Cache is not array/file (needed for locks and rate limits)', ! in_array(config('cache.default'), ['array', 'file'], true), $prod],
            ['Session cookie is secure', (bool) config('session.secure'), $prod],
            ['No account still uses the demo password', ! User::whereIn('email', ['admin@test.com', 'rider@test.com', 'driver@test.com'])->get()->contains(fn ($u) => Hash::check('password123', $u->password)), true],
            ['Loyalty and bonus programs are a conscious choice', true, false],
            // What the apps and the money depend on, reported but never blocking a trial.
            ['Push is a real provider or consciously off', in_array((string) config('push.driver'), ['log', 'fcm'], true), false],
            ['Push keys are present when PUSH_DRIVER=fcm', config('push.driver') !== 'fcm' || (bool) config('push.fcm.project_id') && is_file((string) config('push.fcm.credentials')), false],
            ['SMS provider is real or consciously off', in_array((string) config('sms.driver'), ['twilio', 'log', 'none'], true), false],
            ['No card gateway is connected', ! PaymentGatewayRegistry::hasActiveGateway(), false],
            ['Cash is on (riders can pay)', PlatformSettings::bool('payments_cash_enabled'), true],
            ['At least one payment method is available', PaymentMethods::available() !== [], true],
        ];
        $bad = 0;
        foreach ($checks as [$label, $ok, $required]) {
            $this->line(($ok ? '  [ok]   ' : ($required ? '  [FAIL] ' : '  [warn] ')).$label);
            $bad += (! $ok && $required) ? 1 : 0;
        }
        $this->newLine();
        $this->line($bad ? "{$bad} required check(s) failed." : 'All required checks passed.');

        return $bad ? self::FAILURE : self::SUCCESS;
    }
}
