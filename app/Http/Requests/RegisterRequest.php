<?php

namespace App\Http\Requests;

use App\Rules\EgyptianNationalId;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // The four parts are what the person is called: first, father,
            // grandfather, family. `name` stays accepted for older clients.
            'name' => 'nullable|string|max:255',
            'name_parts' => 'required|array|size:4',
            'name_parts.*' => 'required|string|min:2|max:60',
            // The identity key: one account per national ID, and the number has
            // to be a real Egyptian number, not just fourteen characters.
            'national_id' => ['required', 'string', 'digits:14', new EgyptianNationalId, Rule::unique('users', 'national_id')],
            'email' => 'required|email|unique:users,email',
            'phone' => 'required|string|unique:users,phone',
            'password' => 'required|string|min:8|confirmed',
            'role' => 'required|string|in:rider,driver',
            'gender' => 'nullable|string',
            'referral_code' => ['nullable', 'string', 'max:12', Rule::exists('users', 'referral_code')],
        ];
    }

    public function messages(): array
    {
        return [
            'national_id.required' => 'الرقم القومي مطلوب.',
            'national_id.digits' => 'الرقم القومي لازم يكون ١٤ رقم.',
            'national_id.unique' => 'فيه حساب مسجل بالرقم القومي ده بالفعل. كل رقم قومي ليه حساب واحد.',
            'name_parts.required' => 'الاسم الرباعي مطلوب.',
            'name_parts.size' => 'الاسم لازم يتكتب بأربع أجزاء: الاسم، اسم الأب، اسم الجد، اسم العيلة.',
            'name_parts.*.min' => 'كل جزء من الاسم لازم يكون حرفين على الأقل.',
        ];
    }
}
