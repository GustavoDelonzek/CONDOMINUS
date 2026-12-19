<?php

namespace App\Models;

use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt at a task in the WhatsApp bot (#43): it starts at the menu
 * and ends when the flow is completed, cancelled, handed off or left idle
 * for TIMEOUT_MINUTES. The next message then opens a new conversation.
 */
class BotConversation extends Model
{
    use HasFactory, HasUuids;

    public const TIMEOUT_MINUTES = 30;

    protected $fillable = [
        'condominium_id',
        'user_id',
        'unit_id',
        'phone',
        'state',
        'data',
        'flow',
    ];

    protected $attributes = [
        'data' => '{}',
        'message_count' => 0,
        'invalid_input_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'state' => BotState::class,
            'flow' => BotFlow::class,
            'outcome' => ConversationOutcome::class,
            'data' => 'array',
            'started_at' => 'immutable_datetime',
            'last_activity_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $conversation) {
            $now = CarbonImmutable::now();
            $conversation->started_at ??= $now;
            $conversation->last_activity_at ??= $now;
            $conversation->expires_at ??= $now->addMinutes(self::TIMEOUT_MINUTES);
        });
    }

    /** @param Builder<self> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    /**
     * Open and idle past its deadline: closed as abandoned the next time
     * it is touched, or by the scheduled sweep.
     *
     * @param  Builder<self>  $query
     */
    public function scopeExpired(Builder $query): void
    {
        $query->whereNull('ended_at')->where('expires_at', '<=', CarbonImmutable::now());
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }

    public function isExpired(): bool
    {
        return $this->isOpen() && $this->expires_at->lte(CarbonImmutable::now());
    }

    /**
     * Count a message from the resident and push the deadline forward.
     */
    public function touchActivity(bool $invalid = false): void
    {
        $now = CarbonImmutable::now();
        $this->message_count++;
        if ($invalid) {
            $this->invalid_input_count++;
        }
        $this->last_activity_at = $now;
        $this->expires_at = $now->addMinutes(self::TIMEOUT_MINUTES);
    }

    /**
     * End the conversation. An abandoned one ends when it expired, not when
     * it was noticed, so its duration is not inflated.
     */
    public function close(ConversationOutcome $outcome): void
    {
        $this->outcome = $outcome;
        $this->ended_at = $outcome === ConversationOutcome::ABANDONED
            ? $this->expires_at
            : CarbonImmutable::now();
        $this->save();
    }

    public function condominium(): BelongsTo
    {
        return $this->belongsTo(Condominium::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
