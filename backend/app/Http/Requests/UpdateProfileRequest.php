<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'institution_name' => ['nullable', 'string', 'min:2', 'max:150'],
            'first_name' => ['nullable', 'string', 'min:1', 'max:50'],
            'last_name' => ['nullable', 'string', 'min:1', 'max:50'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'current_password' => ['nullable', 'string', 'max:128'],
            'contact_no' => ['nullable', 'string', 'max:15'],
            'phone' => ['nullable', 'string', 'max:15'],
            'address' => ['nullable', 'string', 'max:150'],
            'school_name' => ['nullable', 'string', 'min:2', 'max:100'],
        ];
    }
}
