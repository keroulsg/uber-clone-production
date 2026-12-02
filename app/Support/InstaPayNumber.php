<?php

namespace App\Support;

/**
 * Validates and normalises what a captain enters as his InstaPay destination:
 * an Egyptian mobile number (stored as 01xxxxxxxxx) or an InstaPay address (name@instapay).
 */
class InstaPayNumber
{
    /** @return string|null the normalised value, or null when it is not a valid Egyptian InstaPay destination */
    public static function normalize(?string $raw): ?string
    {
        $v = trim((string) $raw);
        if ($v === '') {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9._-]{3,30}@instapay$/i', $v)) {
            return mb_strtolower($v);
        }

        // Arabic-Indic digits, spaces, dashes and the country prefix are all accepted on input
        $digits = strtr($v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $digits = preg_replace('/[\s\-().]/', '', $digits);
        $digits = preg_replace('/^(\+20|0020|20)(?=1)/', '0', $digits);

        return preg_match('/^01[0125]\d{8}$/', $digits) ? $digits : null;
    }
}
