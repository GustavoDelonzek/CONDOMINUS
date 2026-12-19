<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A file attached to an occurrence (#11). It lives on the private "local"
 * disk at $path and reaches the panel only through the authenticated
 * route occurrences/{occurrence}/media/{media}.
 */
class OccurrenceMedia extends Model
{
    use HasUuids, SoftDeletes;

    /** Disk of the files: storage/app/private, never served publicly. */
    public const DISK = 'local';

    protected $table = 'occurrence_media';

    protected $fillable = [
        'occurrence_id',
        'path',
        'media_type',
        'mime_type',
        'size_bytes',
        'provider_message_id',
        'uploaded_at',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'uploaded_at' => 'datetime',
        ];
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(Occurrence::class, 'occurrence_id', 'id');
    }
}
