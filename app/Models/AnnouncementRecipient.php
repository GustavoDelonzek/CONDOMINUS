<?php

namespace App\Models;

use App\Enums\AnnouncementRecipientStatus;
use App\Enums\MessageStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person an announcement goes to (#17). See the migration.
 *
 * @property string $id
 * @property string $announcement_id
 * @property string $user_id
 * @property AnnouncementRecipientStatus $status
 * @property string|null $error
 * @property string|null $message_log_id
 * @property bool $confirmation_requested
 * @property \Carbon\CarbonImmutable|null $first_attempt_at
 * @property \Carbon\CarbonImmutable|null $deferred_until
 * @property \Carbon\CarbonImmutable|null $sent_at
 * @property \Carbon\CarbonImmutable|null $confirmed_at
 * @property-read User|null $user
 * @property-read MessageLog|null $messageLog
 * @property-read Announcement $announcement
 */
class AnnouncementRecipient extends Model
{
    use HasUuids;

    protected $table = 'announcement_recipients';

    protected $fillable = [
        'announcement_id',
        'user_id',
        'status',
        'error',
        'message_log_id',
        'confirmation_requested',
        'first_attempt_at',
        'deferred_until',
        'sent_at',
        'confirmed_at',
    ];

    protected $attributes = [
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'status' => AnnouncementRecipientStatus::class,
            'confirmation_requested' => 'boolean',
            'first_attempt_at' => 'immutable_datetime',
            'deferred_until' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
        ];
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function messageLog(): BelongsTo
    {
        return $this->belongsTo(MessageLog::class)->withTrashed();
    }

    /**
     * The status the panel shows: one handed to the sending whose message
     * then failed (message_logs, #36) is failed. Needs messageLog loaded.
     */
    public function effectiveStatus(): AnnouncementRecipientStatus
    {
        return $this->status === AnnouncementRecipientStatus::SENT && $this->messageLog?->getAttribute('status') === MessageStatus::FAILED
            ? AnnouncementRecipientStatus::FAILED
            : $this->status;
    }
}
