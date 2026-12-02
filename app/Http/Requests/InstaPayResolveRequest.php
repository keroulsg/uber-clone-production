<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InstaPayResolveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // role and ownership are enforced by route middleware and the controller
    }

    public function rules(): array
    {
        return ['outcome' => 'required|in:paid,unpaid', 'note' => 'nullable|string|max:500'];
    }
}
