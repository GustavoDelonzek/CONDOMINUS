<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class WhatsAppWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Minimal shape of a provider event (#8). Events the bot does not handle
     * still pass and are ignored by the provider's extractPayloadData().
     */
    public function rules(): array
    {
        return [
            'event' => ['required', 'string'],
            'data' => ['required', 'array'],
        ];
    }
}
