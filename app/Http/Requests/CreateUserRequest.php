<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class CreateUserRequest extends FormRequest
{
    /**
     * Only platform super admins may create users here. Resident
     * registration by the syndic is handled by /residents (#15).
     */
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_super_admin;
    }

    public function rules(): array
    {
        return [
            'full_name' => 'required',
            'email' => 'required|email|unique:users,email',
            'phone_number' => 'required|unique:users,phone_number',
            'chat_lid' => ['nullable', 'string', 'unique:users,chat_lid'],
            'password' => [
                'required',
                'string',
                Password::min(8)
                    ->mixedCase()
                    ->letters()
                    ->numbers()
                    ->symbols(),
                'confirmed',
            ],
            'role' => ['required', 'string', 'in:company_admin,syndic,resident'],
            'condominium_id' => ['required', 'uuid', 'exists:condominiums,id'],
            'unit_id' => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('role') === 'resident'),
                'uuid',
                Rule::exists('units', 'id')->where('condominium_id', $this->input('condominium_id')),
            ],
        ];
    }
}
