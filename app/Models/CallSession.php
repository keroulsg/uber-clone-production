<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CallSession extends Model
{
    protected $fillable = [
        'ride_id', 'caller_user_id', 'callee_user_id', 'caller_role', 'kind', 'provider',
        'provider_call_id', 'offer', 'answer', 'ice_caller', 'ice_callee',
        'masked_number', 'status', 'started_at', 'ended_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'offer' => 'array',
            'answer' => 'array',
            'ice_caller' => 'array',
            'ice_callee' => 'array',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function isLive(): bool
    {
        return in_array($this->status, ['ringing', 'active'], true) && $this->expires_at->isFuture();
    }
}
