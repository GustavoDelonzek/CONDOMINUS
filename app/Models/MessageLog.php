<?php

namespace App\Models;

use App\Enums\MessageStatus;
use App\Models\Concerns\BelongsToCondominium;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class MessageLog extends Model
{
    use BelongsToCondominium, HasUuids, MassPrunable, SoftDeletes;

    protected $table = 'message_logs';

    protected $fillable = [
        'condominium_id',
        'user_id',
        'reservation_id',
        'phone_number',
        'direction',
        'status',
        'provider_message_id',
        'error',
        'content',
        'media_url',
    ];

    protected function casts(): array
    {
        return [
            'status' => MessageStatus::class,
        ];
    }

    /**
     * Retention (#6): messages older than config('privacy.message_log_retention_months')
     * are deleted for good by the daily model:prune (routes/console.php),
     * soft-deleted ones included.
     */
    public function prunable(): Builder
    {
        // At least one month, so a bad setting does not wipe the recent messages.
        $months = max(1, (int) config('privacy.message_log_retention_months'));

        return static::withTrashed()->where('created_at', '<', now()->subMonths($months));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** The reservation a notice to the resident is about (#16). */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class, 'reservation_id', 'id');
    }

    public function condominium(): BelongsTo
    {
        return $this->belongsTo(Condominium::class, 'condominium_id', 'id');
    }
}
