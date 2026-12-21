<?php

namespace App\Repositories;

use App\Models\PromoCode;

class PromoCodeRepository
{
    public function findByCode(string $code): ?PromoCode
    {
        return PromoCode::where('code', $code)->where('is_active', true)->first();
    }

    /** Any code, active or stopped, so the rider can be told why it was refused. */
    public function findByCodeAny(string $code): ?PromoCode
    {
        return PromoCode::where('code', $code)->first();
    }

    public function incrementUsed(int $id): bool
    {
        return PromoCode::where('id', $id)->increment('used_count');
    }
}
