<?php

namespace App\Services;

use App\Enums\PromoType;
use App\Models\PromoCode;
use App\Repositories\PromoCodeRepository;

/**
 * A coupon the rider types at booking: fixed EGP or a percentage, with a floor and a cap.
 *
 * Every answer carries a machine reason and an Arabic sentence, so the app can show the rider
 * why a code was refused without inventing its own wording.
 */
class PromoService
{
    public const OK = 'ok';

    public const NOT_FOUND = 'not_found';

    public const INACTIVE = 'inactive';

    public const EXPIRED = 'expired';

    public const USED_UP = 'used_up';

    public const MIN_FARE = 'min_fare';

    public const EMPTY = 'empty';

    public function __construct(private PromoCodeRepository $promos) {}

    /**
     * @return array{valid: bool, code: ?string, discount: float, reason: string, message: string, message_ar: string}
     */
    public function quote(?string $code, float $fare): array
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '') {
            return $this->refuse(self::EMPTY, 'No code entered', 'مفيش كود متكتوب');
        }

        $promo = $this->promos->findByCodeAny($code);
        if (! $promo) {
            return $this->refuse(self::NOT_FOUND, 'This code is not valid', 'الكود ده مش صحيح');
        }

        if (! $promo->is_active) {
            return $this->refuse(self::INACTIVE, 'This code is no longer active', 'الكود ده اتوقف');
        }

        if ($promo->expires_at && $promo->expires_at->isPast()) {
            return $this->refuse(self::EXPIRED, 'This code has expired', 'الكود ده انتهت صلاحيته');
        }

        if ($promo->usage_limit !== null && $promo->used_count >= $promo->usage_limit) {
            return $this->refuse(self::USED_UP, 'This code has been used up', 'الكود ده خلص عدد مرات استخدامه');
        }

        if ($promo->min_ride_amount !== null && $fare > 0 && $fare < (float) $promo->min_ride_amount) {
            $min = rtrim(rtrim(number_format((float) $promo->min_ride_amount, 2, '.', ''), '0'), '.');

            return $this->refuse(
                self::MIN_FARE,
                "This code needs a ride of at least {$min} EGP",
                "الكود ده بيشتغل على رحلة بـ{$min} جنيه على الأقل"
            );
        }

        $type = $promo->type instanceof \BackedEnum ? (string) $promo->type->value : (string) $promo->type;
        $discount = in_array($type, ['percentage', 'percent'], true)
            ? $fare * ((float) $promo->value / 100)
            : (float) $promo->value;

        if ($promo->max_discount !== null) {
            $discount = min($discount, (float) $promo->max_discount);
        }

        if ($fare > 0) {
            $discount = min($discount, $fare);
        }

        $discount = round($discount, 2);

        return [
            'valid' => true,
            'code' => $promo->code,
            'discount' => $discount,
            'reason' => self::OK,
            'message' => 'Code applied',
            'message_ar' => 'تم تطبيق الكود: خصم '.rtrim(rtrim(number_format($discount, 2, '.', ''), '0'), '.').' جنيه',
        ];
    }

    /**
     * Count one use. Atomic and bounded: two bookings racing for the last use cannot both take it,
     * and a code that reached its limit is never incremented past it.
     */
    public function consume(string $code): bool
    {
        $promo = $this->promos->findByCodeAny(strtoupper(trim($code)));
        if (! $promo) {
            return false;
        }

        $query = PromoCode::where('id', $promo->id);
        if ($promo->usage_limit !== null) {
            $query->whereColumn('used_count', '<', 'usage_limit');
        }

        return $query->increment('used_count') > 0;
    }

    /** @return array{valid: bool, code: null, discount: float, reason: string, message: string, message_ar: string} */
    private function refuse(string $reason, string $message, string $messageAr): array
    {
        return ['valid' => false, 'code' => null, 'discount' => 0.0, 'reason' => $reason, 'message' => $message, 'message_ar' => $messageAr];
    }

    /** The type as a string, for callers that do not want to know about the enum. */
    public static function typeOf(PromoCode $promo): string
    {
        $type = $promo->type;

        return $type instanceof PromoType ? $type->value : (string) $type;
    }
}
