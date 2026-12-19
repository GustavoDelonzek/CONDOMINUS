<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Membership extends Model
{
    use HasFactory, hasUuids, SoftDeletes;

    protected $table = 'memberships';

    protected $fillable = [
        'user_id',
        'condominium_id',
        'unit_id',
        'role',
        'relationship',
        'display_name',
        'is_active',
        'starts_at',
        'ends_at',
        'notify_new_occurrences',
    ];

    protected function casts(): array
    {
        return [
            'notify_new_occurrences' => 'boolean',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * Management links first (syndic, company admin): a syndic may also be
     * a resident of a unit in the same condominium (#15).
     */
    public function scopeManagementFirst(Builder $query): Builder
    {
        return $query->orderByRaw("CASE memberships.role WHEN 'syndic' THEN 0 WHEN 'company_admin' THEN 1 ELSE 2 END");
    }

    /**
     * The name this condominium gave to the person, or the person's own.
     */
    public function displayName(): ?string
    {
        return $this->display_name ?? $this->user?->full_name;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function condominium(): BelongsTo
    {
        return $this->belongsTo(Condominium::class, 'condominium_id', 'id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id', 'id');
    }
}
