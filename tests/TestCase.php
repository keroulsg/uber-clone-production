<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * A well formed Egyptian national ID for tests: born 15 April 1999 in Giza,
     * with a serial that keeps every generated number different. The check digit
     * follows the same mod-11 rule the registration rule enforces.
     */
    protected function nationalId(int $serial = 1): string
    {
        $base = sprintf('2990415%02d%04d', 21, $serial % 10000);
        $weights = [2, 7, 6, 5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $sum = 0;
        for ($i = 0; $i < 13; $i++) {
            $sum += (int) $base[$i] * $weights[$i];
        }
        $remainder = $sum % 11;
        $check = $remainder === 0 ? 1 : (11 - $remainder);
        if ($check === 10) {
            $check = 0;
        }

        return $base.$check;
    }

    private static int $nidCounter = 0;

    /** A national ID that no other registration in the same test has used. */
    protected function freshNationalId(): string
    {
        return $this->nationalId(++self::$nidCounter + 500);
    }

    /** The four parts every registration now carries. */
    protected function nameParts(): array
    {
        return ['محمد', 'أحمد', 'علي', 'حسن'];
    }
}
