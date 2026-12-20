<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

class StoreCommonAreaRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string',
            // How many people the area holds; only shown in the panel (FRONT #25).
            'capacity' => 'sometimes|nullable|integer|min:1|max:10000',
            'booking_rules' => 'sometimes|array',
            'booking_rules.opens_at' => 'sometimes|nullable|date_format:H:i',
            'booking_rules.closes_at' => 'sometimes|nullable|date_format:H:i',
            'booking_rules.min_advance_hours' => 'sometimes|nullable|integer|min:0',
            'booking_rules.max_duration_hours' => 'sometimes|nullable|integer|min:1',
            'booking_rules.max_reservations_per_unit_per_month' => 'sometimes|nullable|integer|min:1',
            'booking_rules.requires_approval' => 'sometimes|nullable|boolean',
            'booking_rules.fee' => 'sometimes|nullable|numeric|min:0',
            // Fixed periods (#41); none means one, "Dia inteiro", from opens_at to closes_at.
            // An end not after the start ends the next day.
            'booking_rules.slots' => 'sometimes|nullable|array|max:8',
            'booking_rules.slots.*.label' => 'required|string|max:24',
            'booking_rules.slots.*.start' => 'required|date_format:H:i',
            'booking_rules.slots.*.end' => 'required|date_format:H:i',
            'booking_rules.max_advance_days' => 'sometimes|nullable|integer|min:1|max:365',
            // Hours before the start until which the resident can cancel a confirmed reservation (#42).
            'booking_rules.cancel_until_hours' => 'sometimes|nullable|integer|min:0|max:720',
            // 'photo' => 'sometimes|image|mimes:jpeg,png,jpg,gif,svg', TODO: adicionar validação quando integrar com gcp
            'condominium_id' => 'required|exists:condominiums,id',
        ];
    }
}
