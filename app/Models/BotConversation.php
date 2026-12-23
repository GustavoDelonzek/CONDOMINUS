<?php

namespace App\Models;

use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Http\Enums\EnumRoleUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One attempt at a task in the WhatsApp bot (#43): it opens at the menu
 * (the task itself is measured from its choice, see startFlow())
 * and ends when the flow is completed, cancelled, handed off or left idle
 * for TIMEOUT_MINUTES. The next message then opens a new conversation.
 *
 * Rows with a flow are the tasks measured in the evaluation (#48). Rows
 * without one are time spent in the menu or in "anything else?": they end
 * as cancelled ("não" to "anything else?") or abandoned, and are not
 * tasks. "sair" in the menu just shows it again.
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
        'flow_message_offset' => 0,
        'flow_invalid_offset' => 0,
    ];

    protected function casts(): array
    {
        return [
            'state' => BotState::class,
            'flow' => BotFlow::class,
            'outcome' => ConversationOutcome::class,
            'started_at' => 'immutable_datetime',
            'flow_started_at' => 'immutable_datetime',
            'goal_reached_at' => 'immutable_datetime',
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
            // Opened already in a task ("síndico" in the middle of another).
            if ($conversation->flow !== null) {
                $conversation->flow_started_at ??= $conversation->started_at;
            }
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
     * The message just counted chose the task: its time and messages are
     * measured from here (#98), not from the menu, the onboarding or the
     * end of the previous task, when this conversation was opened.
     */
    public function startFlow(BotFlow $flow): void
    {
        if ($this->flow === null) {
            $this->flow_started_at = CarbonImmutable::now();
            $this->flow_message_offset = max(0, $this->message_count - 1);
            $this->flow_invalid_offset = $this->invalid_input_count;
        }
        $this->flow = $flow;
    }

    /** What the resident came for was just delivered (#99): the task may end here. */
    public function reachGoal(): void
    {
        $this->goal_reached_at = CarbonImmutable::now();
        $this->goal_message_count = $this->message_count;
        $this->goal_invalid_count = $this->invalid_input_count;
    }

    /**
     * Answers collected so far in the flow. Always a JSON object in the
     * database, also when empty: json_encode([]) would write an array.
     */
    protected function data(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? [] : json_decode($value, true),
            set: fn (?array $value) => $value ? json_encode($value) : '{}',
        );
    }

    /**
     * End the conversation, saving any pending change with it. Returns
     * false, and reloads the row, when it was already ended elsewhere: a
     * conversation is closed once, by whoever gets there first.
     *
     * An abandoned conversation ends at its deadline, not when it was
     * noticed, so its duration is not inflated; and only if it is still
     * idle in the database, so a sweep holding a stale copy cannot close
     * one the resident has just written to.
     *
     * Leaving a task whose goal was reached (the status of a request was
     * shown, #99) is not giving up: whatever way the resident left, it was
     * completed, at the moment the goal was reached.
     */
    public function close(ConversationOutcome $outcome): bool
    {
        if (! $this->isOpen()) {
            return false;
        }

        $now = CarbonImmutable::now();
        $abandoned = $outcome === ConversationOutcome::ABANDONED;
        $done = $this->goal_reached_at !== null && in_array($outcome, [
            ConversationOutcome::CANCELLED,
            ConversationOutcome::ABANDONED,
            ConversationOutcome::HANDOFF,
        ], true);

        $this->outcome = $done ? ConversationOutcome::COMPLETED : $outcome;
        $this->ended_at = match (true) {
            $done => $this->goal_reached_at,
            $abandoned => $this->expires_at,
            default => $now,
        };
        $this->updated_at = $now;
        if (! $done) {
            $this->goal_message_count = null;
            $this->goal_invalid_count = null;
        }

        $attributes = $this->getDirty();
        $query = static::query()->whereKey($this->getKey())->whereNull('ended_at');
        if ($abandoned) {
            $attributes['ended_at'] = DB::raw($done ? 'goal_reached_at' : 'expires_at');
            $query->where('expires_at', '<=', $now);
        }

        if ($query->update($attributes) !== 1) {
            $this->refresh();

            return false;
        }

        if ($abandoned) {
            $this->refresh();
        } else {
            $this->syncOriginal();
        }

        return true;
    }

    /**
     * End an idle conversation. One that never got a message (the "anything
     * else?" opened after a task, left unanswered) is deleted instead: it
     * holds no attempt at anything and would only inflate the abandonment
     * rate (#48). Same guards as close(): only if still open and idle.
     */
    public function expire(): bool
    {
        if ($this->flow !== null || $this->message_count > 0) {
            return $this->close(ConversationOutcome::ABANDONED);
        }

        return static::query()
            ->whereKey($this->getKey())
            ->whereNull('ended_at')
            ->where('message_count', 0)
            ->where('expires_at', '<=', CarbonImmutable::now())
            ->delete() === 1;
    }

    /**
     * Let go of a conversation the resident did not go on with (#29): one
     * that never got a message and has no task is deleted, like an idle
     * one in expire(); any other ends as cancelled.
     */
    public function dismiss(): void
    {
        if ($this->flow === null && $this->message_count === 0) {
            static::query()->whereKey($this->getKey())->whereNull('ended_at')->delete();
            $this->exists = false;

            return;
        }

        $this->close(ConversationOutcome::CANCELLED);
    }

    /**
     * A porter's conversation (#90): no unit, and an active porter link
     * here. A unit always wins: someone who is resident and porter in the
     * same condominium talks as the resident of the unit (the one the
     * conversation started with, or the one chosen).
     */
    public function isPorter(): bool
    {
        if ($this->unit_id !== null) {
            return false;
        }

        return Membership::where('user_id', $this->user_id)
            ->where('condominium_id', $this->condominium_id)
            ->where('role', EnumRoleUser::PORTER->value)
            ->where('is_active', true)
            ->whereNull('unit_disputed_at')
            ->exists();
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
