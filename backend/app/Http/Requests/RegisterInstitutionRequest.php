<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class RegisterInstitutionRequest extends FormRequest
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
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:64'],
            'school_name' => ['nullable', 'string', 'min:2', 'max:100'],
            'institution_name' => ['nullable', 'string', 'min:2', 'max:100'],
            'rep_name' => ['nullable', 'string', 'min:2', 'max:50'],
            'first_name' => ['nullable', 'string', 'min:1', 'max:50'],
            'last_name' => ['nullable', 'string', 'min:1', 'max:50'],
            'phone' => ['required', 'regex:/^09\d{9}$/'],
            'contact_no' => ['nullable', 'regex:/^09\d{9}$/'],
            'address' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:150'],
            'document' => ['required_without_all:proof_document,proof_file,file', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:10240'],
            'proof_document' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:10240'],
            'proof_file' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:10240'],
            'file' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:10240'],
            'terms' => ['sometimes', 'accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'document.required_without_all' => 'A proof document (PDF, PNG, or JPG) is required.',
            'document.mimes' => 'The proof document must be a PDF, PNG, JPG, or JPEG file.',
            'document.max' => 'The proof document may not exceed 10MB in size.',
            'proof_document.mimes' => 'The proof document must be a PDF, PNG, JPG, or JPEG file.',
            'proof_document.max' => 'The proof document may not exceed 10MB in size.',
            'proof_file.mimes' => 'The proof document must be a PDF, PNG, JPG, or JPEG file.',
            'proof_file.max' => 'The proof document may not exceed 10MB in size.',
            'file.mimes' => 'The proof document must be a PDF, PNG, JPG, or JPEG file.',
            'file.max' => 'The proof document may not exceed 10MB in size.',
            'phone.regex' => 'The phone number must be a valid 11-digit number.',
            'contact_no.regex' => 'The phone number must be a valid 11-digit number.',
        ];
    }
}
