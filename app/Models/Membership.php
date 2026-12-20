<?php

namespace App\Models;

use App\Tenancy\TenantContext;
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
        'unit_confirmed_at',
        'unit_disputed_at',
        'privacy_notice_ack_at',
        'privacy_notice_version',
        'announcements_opted_out_at',
    ];

    protected function casts(): array
    {
        return [
            'notify_new_occurrences' => 'boolean',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'unit_confirmed_at' => 'datetime',
            'unit_disputed_at' => 'datetime',
            'privacy_notice_ack_at' => 'datetime',
            'announcements_opted_out_at' => 'datetime',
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
     * Onboarding in the bot (#44): "disputed" when the person said the
     * unit is not theirs, "confirmed" once they said it is, else "pending".
     */
    public function onboardingStatus(): string
    {
        return match (true) {
            $this->unit_disputed_at !== null => 'disputed',
            $this->unit_confirmed_at !== null => 'confirmed',
            default => 'pending',
        };
    }

    /**
     * Whether the person acknowledged the current privacy notice (#6) for
     * this link. Acknowledgment, not consent (LGPD art. 9): the bot shows
     * the notice again before the menu until it is recorded.
     */
    public function acknowledgedPrivacyNotice(): bool
    {
        return $this->privacy_notice_ack_at !== null
            && $this->privacy_notice_version === config('privacy.notice_version');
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

    /**
     * The route binding ({resident}, {membership}) finds only links of the
     * panel's condominium (#45): another condominium's answers 404. Not a
     * global scope as in BelongsToCondominium: the links are how the user
     * reaches a condominium, and some checks look at the person's links in
     * other condominiums (ResidentService::ownsPerson).
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $membership = parent::resolveRouteBinding($value, $field);
        $condominiumId = app(TenantContext::class)->condominiumId();

        return $membership && $condominiumId && $membership->getAttribute('condominium_id') !== $condominiumId ? null : $membership;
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
