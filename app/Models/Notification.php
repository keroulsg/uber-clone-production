<?php

namespace App\Models;

use App\Services\PushService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Notification extends Model
{
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'type',
        'notifiable_type',
        'notifiable_id',
        'data',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }

    protected static function boot()
    {
        parent::boot();
        static::created(function (self $model) {
            // Phone push for in-app notifications addressed to a user. After the response, so it never slows a ride action.
            if ($model->notifiable_type === User::class && $model->notifiable_id) {
                /** @var array<string, mixed> $d */
                $d = $model->data ?? [];
                $high = in_array($model->type, config('push.high_priority_types', []), true);
                app(PushService::class)->afterResponse(
                    (int) $model->notifiable_id,
                    (string) ($d['title'] ?? 'Go'),
                    (string) ($d['message'] ?? ''),
                    array_filter(['type' => $model->type, 'ride_id' => $d['ride_id'] ?? null], fn ($v) => $v !== null),
                    $high,
                );
            }
        });
        static::creating(function ($model) {
            if (empty($model->id)) {
                $model->id = (string) Str::uuid();
            }
        });
    }

    public function notifiable()
    {
        return $this->morphTo();
    }
}
