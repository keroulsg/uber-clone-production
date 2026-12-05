<?php

namespace App\Policies;

use App\Models\User;

class VehiclePolicy
{
    public function create(User $user): bool
    {
        return $user->hasRole('driver');
    }

    public function update(User $user, User $model): bool
    {
        return $user->hasRole('driver');
    }
}
