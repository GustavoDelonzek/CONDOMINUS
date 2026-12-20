<?php

namespace App\Http\Resources;

use App\Enums\AnnouncementRecipientStatus;
use App\Models\Unit;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An announcement of the syndic (#17) for the panel, with the recipients
 * per status. The detail (and the answer to its creation) lists each
 * recipient, the phone always masked.
 *
 * @mixin \App\Models\Announcement
 */
class AnnouncementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'audience' => $this->audience,
            'block' => $this->block ? [
                'id' => $this->block->id,
                'name' => $this->block->name,
            ] : null,
            'author' => $this->whenLoaded('author', fn () => $this->author ? [
                'id' => $this->author->id,
                'full_name' => $this->author->full_name,
            ] : null),
            'counts' => [
                'total' => (int) $this->recipients_total,
                'pending' => (int) $this->recipients_pending,
                'sent' => (int) $this->recipients_sent,
                'failed' => (int) $this->recipients_failed,
                'opted_out' => (int) $this->recipients_opted_out,
                'confirmed' => (int) $this->recipients_confirmed,
            ],
            'recipients' => $this->when($this->relationLoaded('recipients'), fn () => $this->recipients()),
            'created_at' => $this->created_at,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function recipients(): array
    {
        $rows = [];

        foreach ($this->resource->recipients as $recipient) {
            $status = $recipient->effectiveStatus();
            $units = [];
            foreach ($recipient->getAttribute('units') ?? [] as $unit) {
                /** @var Unit $unit */
                $units[] = [
                    'id' => $unit->id,
                    'number' => $unit->number,
                    'block' => $unit->block?->getAttribute('name'),
                ];
            }

            $rows[] = [
                'id' => $recipient->id,
                'user_id' => $recipient->user_id,
                'full_name' => $recipient->getAttribute('full_name'),
                'phone_masked' => Phone::mask($recipient->user?->phone_number),
                'units' => $units,
                'status' => $status->value,
                // A short code, never the provider's text: not_eligible, send_failed.
                'error' => $status === AnnouncementRecipientStatus::FAILED ? ($recipient->error ?? 'send_failed') : null,
                'confirmation_requested' => $recipient->confirmation_requested,
                'sent_at' => $recipient->sent_at,
                'confirmed_at' => $recipient->confirmed_at,
            ];
        }

        return $rows;
    }
}
