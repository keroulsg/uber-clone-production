<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    protected $fillable = [
        'name',
        'name_parts',
        'national_id',
        'national_id_verified_at',
        'email',
        'phone',
        'address',
        'city',
        'password',
        'gender',
        'avatar_url',
        'is_active',
        'email_verified_at',
        'phone_verified_at',
        'fcm_token',
        'preferences',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'national_id_verified_at' => 'datetime',
            'name_parts' => 'array',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'preferences' => 'array',
        ];
    }

    protected function getRolesAttribute($value): mixed
    {
        if ($this->relationLoaded('roles')) {
            return $this->getRelationValue('roles');
        }

        return json_decode($value ?? '[]', true) ?? [];
    }

    /** One place for the admin check so super-admin accounts are never locked out of admin routes. */
    public function isAdmin(): bool
    {
        return $this->hasAnyRole(['admin', 'super-admin']);
    }

    public function rider()
    {
        return $this->hasOne(Rider::class);
    }

    public function driver()
    {
        return $this->hasOne(Driver::class);
    }

    public function wallet()
    {
        return $this->hasOne(Wallet::class);
    }

    public function notifications()
    {
        return $this->morphMany(Notification::class, 'notifiable');
    }

    public function banHistories()
    {
        return $this->hasMany(BanHistory::class);
    }

    public function latestBan()
    {
        return $this->hasOne(BanHistory::class)->latestOfMany();
    }
}
