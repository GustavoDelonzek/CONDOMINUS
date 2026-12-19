<?php

namespace App\Http\Requests;

use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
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

    /**
     * Store the phone in E.164 so "(41) 99999-8888" and "+5541999998888"
     * are the same user (#38). Invalid input is kept as typed and rejected
     * by the rules below.
     */
    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone_number');

        if (is_string($phone) && ($e164 = Phone::normalize($phone))) {
            $this->merge(['phone_number' => $e164]);
        }
    }

    public function rules(): array
    {
        return [
            'full_name' => 'required',
            'email' => 'required|email|unique:users,email',
            'phone_number' => ['bail', 'required', 'string', 'phone:INTERNATIONAL', 'unique:users,phone_number'],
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
            // A syndic is told on WhatsApp of new occurrences unless false (#51).
            'notify_new_occurrences' => ['sometimes', 'boolean'],
            'condominium_id' => [
                'bail',
                'required',
                'uuid',
                Rule::exists('condominiums', 'id')->whereNull('deleted_at'),
            ],
            'unit_id' => [
                'bail',
                'nullable',
                Rule::requiredIf(fn () => $this->input('role') === 'resident'),
                'uuid',
                // Only scope by condominium when it is a valid uuid; otherwise
                // condominium_id already fails and Postgres would reject the query.
                ...(Str::isUuid($this->input('condominium_id'))
                    ? [Rule::exists('units', 'id')
                        ->where('condominium_id', $this->input('condominium_id'))
                        ->whereNull('deleted_at')]
                    : []),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'phone_number.phone' => 'The phone number is not valid.',
        ];
    }
}
