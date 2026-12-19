<?php

namespace App\Models;

use App\Models\Concerns\HasProtocolNumber;
use App\Support\ProtocolNumber;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Occurrence extends Model
{
    use HasFactory, HasProtocolNumber, HasUuids, SoftDeletes;

    protected $table = 'occurrences';

    protected $fillable = [
        'condominium_id',
        'user_id',
        'unit_id',
        'number',
        'category',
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

    protected function casts(): array
    {
        return [
            'responded_at' => 'datetime',
            'first_response_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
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

    public function occurrenceMedias(): HasMany
    {
        return $this->hasMany(OccurrenceMedia::class, 'occurrence_id', 'id');
    }
}
