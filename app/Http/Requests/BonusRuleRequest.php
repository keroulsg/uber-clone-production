<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BonusRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // admin role is enforced by route middleware
    }

    public function rules(): array
    {
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => "$req|string|max:80", 'name_ar' => 'nullable|string|max:80',
            'period' => "$req|in:daily,weekly", 'target_trips' => "$req|integer|min:1|max:500",
            'reward_amount' => "$req|numeric|min:1|max:5000",
            'peak_start' => 'nullable|date_format:H:i', 'peak_end' => 'nullable|date_format:H:i|after:peak_start|required_with:peak_start',
            'streak_days' => 'nullable|integer|min:2|max:30',
            'min_rating' => 'nullable|numeric|min:0|max:5', 'min_acceptance_rate' => 'nullable|numeric|min:0|max:100',
            'is_active' => 'sometimes|boolean', 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date|after:starts_at',
        ];
    }
}
