<?php

namespace App\Http\Requests;

use App\Services\Loyalty\LoyaltyConfig;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLoyaltyConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // role and ownership are enforced by route middleware and the controller
    }

    public function rules(): array
    {
        return LoyaltyConfig::rules();
    }
}
