<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InstaPayPaidRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // role and ownership are enforced by route middleware and the controller
    }

    public function rules(): array
    {
        return [
            'reference' => 'nullable|string|max:60|regex:/^[\\p{L}\\p{N} _\\-.\\/]+$/u',
            'proof' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:4096',
        ];
    }
}
