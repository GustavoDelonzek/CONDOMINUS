<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings of a management link (#73). Who may change which link is
 * checked in MembershipService.
 */
class UpdateMembershipRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // The syndic is told on WhatsApp of each new occurrence (#51).
            'notify_new_occurrences' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'notify_new_occurrences.required' => 'Informe se quer receber o aviso de nova ocorrência.',
            'notify_new_occurrences.boolean' => 'Valor inválido para o aviso de nova ocorrência.',
        ];
    }
}
