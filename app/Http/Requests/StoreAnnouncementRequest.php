<?php

namespace App\Http\Requests;

use App\Models\Announcement;
use App\Tenancy\TenantContext;
use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An announcement of the syndic (#17): for every resident (audience
 * "all") or for those of one block of the condominium ("block").
 */
class StoreAnnouncementRequest extends FormRequest
{
    use HasCondominiumContext;

    public const MAX_TITLE = 120;

    /** One WhatsApp message, with the heading and the confirmation lines. */
    public const MAX_BODY = 2000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // One line: it goes in bold (*title*) at the top of the message.
            'title' => ['required', 'string', 'max:'.self::MAX_TITLE, 'not_regex:/[\r\n*]/'],
            'body' => 'required|string|max:'.self::MAX_BODY,
            'audience' => ['required', 'string', Rule::in([Announcement::AUDIENCE_ALL, Announcement::AUDIENCE_BLOCK])],
            // Only for audience "block": a block of this condominium.
            'block_id' => [
                'exclude_unless:audience,'.Announcement::AUDIENCE_BLOCK,
                'required',
                'uuid',
                Rule::exists('blocks', 'id')
                    ->where('condominium_id', app(TenantContext::class)->condominiumId())
                    ->whereNull('deleted_at'),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'title.not_regex' => 'O título deve ter uma linha só, sem asteriscos.',
            'block_id.required' => 'Escolha o bloco do comunicado.',
            'block_id.exists' => 'Bloco não encontrado neste condomínio.',
        ];
    }
}
