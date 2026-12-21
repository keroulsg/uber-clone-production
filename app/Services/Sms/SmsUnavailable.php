<?php

namespace App\Services\Sms;

use RuntimeException;

/** No SMS provider is configured. The caller answers 503 instead of pretending a message went out. */
class SmsUnavailable extends RuntimeException {}
