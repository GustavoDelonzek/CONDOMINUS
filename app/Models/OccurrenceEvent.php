<?php

namespace App\Models;

use App\Enums\OccurrenceActor;
use App\Enums\OccurrenceEventType;
use App\Services\Notifications\PanelNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One entry of an occurrence's timeline (#39). Append-only: rows are never
 * changed (the database refuses UPDATE) and have no updated_at.
 */
class OccurrenceEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'occurrence_events';

    protected $fillable = [
        'occurrence_id',
        'condominium_id',
        'type',
        'actor_type',
        'actor_user_id',
        'body',
        'payload',
    ];

    protected $attributes = [
        'payload' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'type' => OccurrenceEventType::class,
            'actor_type' => OccurrenceActor::class,
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Occurrence events are append-only.');
        });

        // A new occurrence or the resident's information: the bell of the panel (FRONTEND#58).
        static::created(function (self $event) {
            app(PanelNotifier::class)->occurrenceEvent($event);
        });
    }

    /**
     * Only what the resident may see (#70): no internal notes, no record
     * of the notices. Every read of the timeline for a resident uses it.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleToResident(Builder $query): void
    {
        $query->whereIn('type', array_map(fn (OccurrenceEventType $type) => $type->value, OccurrenceEventType::visibleToResident()));
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(Occurrence::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
