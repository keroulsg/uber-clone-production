<?php

namespace App\Services;

use App\Models\PromoCode;
use App\Repositories\PromoCodeRepository;

/** A promo code the rider types at booking: fixed EGP or a percentage, with a floor and a cap. */
class PromoService
{
    public function __construct(private PromoCodeRepository $promos) {}

    /**
     * @return array{valid: bool, code: ?string, discount: float, message: string}
     */
    public function quote(?string $code, float $fare): array
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '') {
            return ['valid' => false, 'code' => null, 'discount' => 0.0, 'message' => 'No code entered'];
        }

        $promo = $this->promos->findByCode($code);
        if (! $promo) {
            return ['valid' => false, 'code' => null, 'discount' => 0.0, 'message' => 'This code is not valid'];
        }

        if ($promo->expires_at && $promo->expires_at->isPast()) {
            return ['valid' => false, 'code' => null, 'discount' => 0.0, 'message' => 'This code has expired'];
        }

        if ($promo->usage_limit !== null && $promo->used_count >= $promo->usage_limit) {
            return ['valid' => false, 'code' => null, 'discount' => 0.0, 'message' => 'This code has been used up'];
        }

        if ($promo->min_ride_amount !== null && $fare > 0 && $fare < (float) $promo->min_ride_amount) {
            return [
                'valid' => false,
                'code' => null,
                'discount' => 0.0,
                'message' => 'This code needs a ride of at least '.rtrim(rtrim((string) $promo->min_ride_amount, '0'), '.').' EGP',
            ];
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

        return [
            'valid' => true,
            'code' => $promo->code,
            'discount' => round($discount, 2),
            'message' => 'Code applied',
        ];
    }

    public function consume(string $code): void
    {
        PromoCode::where('code', $code)->increment('used_count');
    }
}
