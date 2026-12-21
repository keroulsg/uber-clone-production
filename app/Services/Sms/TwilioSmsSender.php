<?php

namespace App\Services\Sms;

use Twilio\Rest\Client;

/** Real SMS through Twilio. Nothing is bought or sent until the account exists and the keys are in the env. */
class TwilioSmsSender implements SmsSender
{
    public function name(): string
    {
        return 'twilio';
    }

    public function send(string $to, string $message): void
    {
        $cfg = (array) config('sms.twilio');
        if (empty($cfg['sid']) || empty($cfg['token']) || (empty($cfg['from']) && empty($cfg['messaging_service_sid']))) {
            throw new SmsUnavailable('Twilio is not configured (TWILIO_SID, TWILIO_AUTH_TOKEN, TWILIO_FROM)');
        }

        $client = new Client($cfg['sid'], $cfg['token']);
        $params = ['body' => $message];
        if (! empty($cfg['messaging_service_sid'])) {
            $params['messagingServiceSid'] = $cfg['messaging_service_sid'];
        } else {
            $params['from'] = $cfg['from'];
        }

        try {
            $client->messages->create($to, $params);
        } catch (\Throwable $e) {
            throw new SmsUnavailable('Twilio rejected the message: '.$e->getMessage(), 0, $e);
        }
    }
}
