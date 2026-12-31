<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The Egyptian national ID: 14 digits, and the number has to make sense.
 *
 * Digits: century (2 = 1900s, 3 = 2000s), YY MM DD of birth, the governorate the
 * birth was registered in (01-35, or 88 for a birth abroad), a four digit serial
 * whose third digit is odd for a male and even for a female, then a check digit.
 *
 * The check digit rule is not published by the Civil Registry; what everyone uses
 * is the community mod-11 scheme (weights 2,7,6,5,4,3,2,7,6,5,4,3,2 over the first
 * 13 digits, check = 11 - sum % 11, with 10 read as 0). When the sum divides by 11
 * exactly the community disagrees on whether the digit is 0 or 1, so both pass here:
 * a real person is never turned away over the one case nobody can settle.
 */
class EgyptianNationalId implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $id = preg_replace('/\D/', '', (string) $value);

        if (strlen($id) !== 14) {
            $fail('الرقم القومي لازم يكون ١٤ رقم.');

            return;
        }

        $century = (int) $id[0];
        if ($century !== 2 && $century !== 3) {
            $fail('الرقم القومي مش صحيح: أول رقم لازم يكون ٢ أو ٣.');

            return;
        }

        $year = ($century === 2 ? 1900 : 2000) + (int) substr($id, 1, 2);
        $month = (int) substr($id, 3, 2);
        $day = (int) substr($id, 5, 2);

        if (! checkdate($month, $day, $year) || $year > (int) date('Y')) {
            $fail('الرقم القومي مش صحيح: تاريخ الميلاد اللي جواه مش تاريخ حقيقي.');

            return;
        }

        $governorate = (int) substr($id, 7, 2);
        if (! ($governorate >= 1 && $governorate <= 35) && $governorate !== 88) {
            $fail('الرقم القومي مش صحيح: كود المحافظة اللي جواه مش معروف.');

            return;
        }

        if (! $this->checkDigitOk($id)) {
            $fail('الرقم القومي مش صحيح: خانة التحقق الأخيرة غلط. راجع الرقم تاني.');
        }
    }

    /** The community mod-11 check over the first 13 digits. */
    public function checkDigitOk(string $id): bool
    {
        $weights = [2, 7, 6, 5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $sum = 0;
        for ($i = 0; $i < 13; $i++) {
            $sum += (int) $id[$i] * $weights[$i];
        }

        $remainder = $sum % 11;
        $actual = (int) $id[13];

        if ($remainder === 0) {
            return $actual === 0 || $actual === 1;
        }

        $expected = 11 - $remainder;

        return $actual === ($expected === 10 ? 0 : $expected);
    }

    /** Century, birth date and gender, read off a number that already passed. */
    public static function parts(string $id): array
    {
        $id = preg_replace('/\D/', '', $id);
        $century = (int) $id[0];
        $year = ($century === 2 ? 1900 : 2000) + (int) substr($id, 1, 2);

        return [
            'birth_date' => sprintf('%04d-%02d-%02d', $year, (int) substr($id, 3, 2), (int) substr($id, 5, 2)),
            'governorate' => substr($id, 7, 2),
            'gender' => ((int) $id[12]) % 2 === 1 ? 'male' : 'female',
        ];
    }
}
