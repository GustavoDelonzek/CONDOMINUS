<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCondominium;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $condominium_id
 * @property string|null $author_id
 * @property string $title
 * @property string $body
 * @property string $audience
 * @property string|null $block_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read Block|null $block
 * @property-read User|null $author
 * @property-read \Illuminate\Database\Eloquent\Collection<int, AnnouncementRecipient> $recipients
 * @property-read int|null $recipients_total
 * @property-read int|null $recipients_pending
 * @property-read int|null $recipients_sent
 * @property-read int|null $recipients_failed
 * @property-read int|null $recipients_opted_out
 * @property-read int|null $recipients_confirmed
 *
 * An announcement of the syndic on WhatsApp (#17), to every resident of
 * the condominium (audience "all") or of one block ("block"). Each person
 * is an AnnouncementRecipient, written to gradually (SendAnnouncements).
 */
class Announcement extends Model
{
    use BelongsToCondominium, HasFactory, HasUuids;

    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_BLOCK = 'block';

    protected $table = 'announcements';

    protected $fillable = [
        'condominium_id',
        'author_id',
        'title',
        'body',
        'audience',
        'block_id',
    ];

    public function condominium(): BelongsTo
    {
        return $this->belongsTo(Condominium::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function block(): BelongsTo
    {
        return $this->belongsTo(Block::class)->withTrashed();
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(AnnouncementRecipient::class);
    }
}
