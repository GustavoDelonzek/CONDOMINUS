<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Test session label ("P01") of a participant of the evaluation (#48),
 * set by the researcher with telemetry:label. See the migration.
 */
class TelemetrySessionLabel extends Model
{
    use HasUuids;

    /** Short codes only ("P01", "T-03"): never a name. */
    public const PATTERN = '/^[A-Z0-9][A-Z0-9_-]{0,15}$/';

    protected $fillable = [
        'condominium_id',
        'user_id',
        'label',
    ];

    public function condominium(): BelongsTo
    {
        return $this->belongsTo(Condominium::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
