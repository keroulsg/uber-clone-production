<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InstaPayDisputeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // role and ownership are enforced by route middleware and the controller
    }

    public function rules(): array
    {
        return ['reason' => 'required|string|min:3|max:500'];
    }
}
