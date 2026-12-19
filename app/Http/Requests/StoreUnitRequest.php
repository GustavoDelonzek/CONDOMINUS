<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUnitRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'condominium_id' => 'required|exists:condominiums,id',
            'block_id' => [
                'required',
                // The block must belong to the same condominium as the unit.
                Rule::exists('blocks', 'id')->where('condominium_id', $this->input('condominium_id')),
            ],
            'number' => 'required|string', // TODO: unique baseado no condominium e block id
            'floor' => 'required|string',
        ];
    }
}
