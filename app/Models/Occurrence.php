<?php

namespace App\Models;

use App\Enums\OccurrenceActor;
use App\Enums\OccurrenceCategory;
use App\Enums\OccurrenceEventType;
use App\Enums\OccurrenceStatus;
use App\Http\Services\DashboardService;
use App\Models\Concerns\BelongsToCondominium;
use App\Models\Concerns\HasProtocolNumber;
use App\Support\ProtocolNumber;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Occurrence extends Model
{
    use BelongsToCondominium, HasFactory, HasProtocolNumber, HasUuids, SoftDeletes;

    protected $table = 'occurrences';

    protected $fillable = [
        'condominium_id',
        'user_id',
        'unit_id',
        'category',
        'title',
        'channel',
        'description',
        'status',
        'priority',
        'admin_response',
        'responded_at',
        'first_response_at',
        'resolved_at',
        'closed_at',
    ];

    public static function protocolKind(): string
    {
        return ProtocolNumber::OCCURRENCE;
    }

    /**
     * Where an occurrence without a unit comes from: only a porter registers
     * one (#90), about the entrance or a common area.
     */
    public const NO_UNIT_LOCATION = 'Portaria';

    /** Length of the start of the description kept in a derived title. */
    public const TITLE_EXCERPT = 60;

    /**
     * Without a title or a priority, they come from the category and the
     * description (#40). Every occurrence starts its timeline with a
     * "created" event (#39), credited to the resident it belongs to.
     * Answering one drops the cached summary of the panel (FRONTEND#61).
     */
    protected static function booted(): void
    {
        static::creating(function (self $occurrence) {
            $occurrence->priority ??= $occurrence->category->defaultPriority();
            $occurrence->title ??= self::titleFor($occurrence->category, (string) $occurrence->description);
        });

        static::created(function (self $occurrence) {
            $occurrence->events()->create([
                'condominium_id' => $occurrence->condominium_id,
                'type' => OccurrenceEventType::CREATED,
                'actor_type' => OccurrenceActor::RESIDENT,
                'actor_user_id' => $occurrence->user_id,
                'payload' => [
                    'channel' => $occurrence->channel ?? 'panel',
                    'category' => $occurrence->category->value,
                    'priority' => $occurrence->priority,
                ],
            ]);
        });

        // Answered or moved on: it leaves the pending list of the panel's
        // home and the menu counter at once (FRONTEND#58, FRONTEND#61).
        static::updated(function (self $occurrence) {
            if ($occurrence->wasChanged(['status', 'first_response_at'])) {
                DashboardService::forget($occurrence->condominium_id);
            }
        });
    }

    /**
     * "Água pingando no teto da garagem": the description cut at
     * TITLE_EXCERPT characters, on one line. The category is not repeated in
     * it, since the panel shows it beside the title (FRONT #63); it is the
     * title only when there is no description.
     */
    public static function titleFor(OccurrenceCategory $category, string $description): string
    {
        $excerpt = Str::limit(Str::squish($description), self::TITLE_EXCERPT, '…', preserveWords: true);

        return $excerpt === '' ? $category->label() : $excerpt;
    }

    /**
     * "Bloco A - 101", "Unidade 101", or "Portaria" for one without a unit
     * (#90). A removed unit (soft-deleted) shows "—".
     */
    public function locationLabel(): string
    {
        if ($this->unit_id === null) {
            return self::NO_UNIT_LOCATION;
        }

        /** @var Unit|null $unit */
        $unit = $this->unit;
        /** @var Block|null $block */
        $block = $unit?->block;

        return match (true) {
            $unit === null => '—',
            $block !== null => "{$block->name} - {$unit->number}",
            default => "Unidade {$unit->number}",
        };
    }

    public function statusEnum(): OccurrenceStatus
    {
        return OccurrenceStatus::from($this->status);
    }

    protected function casts(): array
    {
        return [
            'category' => OccurrenceCategory::class,
            'responded_at' => 'datetime',
            'first_response_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            // Rating of the service (#29), written by the bot only.
            'rating_requested_at' => 'datetime',
            'resolution_confirmed' => 'boolean',
            'rating' => 'integer',
            'rated_at' => 'datetime',
        ];
    }

    public function condominium(): BelongsTo
    {
        return $this->belongsTo(Condominium::class, 'condominium_id', 'id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id', 'id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * Timeline, oldest first (#39).
     */
    public function events(): HasMany
    {
        return $this->hasMany(OccurrenceEvent::class)->orderBy('created_at')->orderBy('seq');
    }

    public function occurrenceMedias(): HasMany
    {
        return $this->hasMany(OccurrenceMedia::class, 'occurrence_id', 'id');
    }
}
