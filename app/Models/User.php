<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, HasUuids, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'full_name',
        'email',
        'password',
        'phone_number',
        'wa_jid',
        'chat_lid',
        'photo_url',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Pega o identificador que será guardado no token (geralmente o ID do user)
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Adiciona dados extras no token se precisar (aqui deixamos vazio)
     */
    public function getJWTCustomClaims()
    {
        return [];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'user_id', 'id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class, 'user_id', 'id');
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(Occurrence::class, 'user_id', 'id');
    }

    public function condominiums(): BelongstoMany
    {
        return $this->belongsToMany(
            Condominium::class,
            'memberships',
            'user_id',
            'condominium_id'
        )->withPivot([
            'role',
            'unit_id',
            'is_active',
        ])->withTimestamps();
    }

    /**
     * Eager load for displayNameIn() on the `user` of a listing (#80): only
     * the links of this condominium, so the name of another never leaks.
     *
     * @return array<string, \Closure>
     */
    public static function withMembershipsIn(string $condominiumId): array
    {
        return ['user.memberships' => fn ($query) => $query->where('condominium_id', $condominiumId)];
    }

    /**
     * The name this condominium gave to the person (memberships.display_name,
     * #15), or the person's own. With several links there, the one of the
     * unit wins, then the oldest (id breaks ties, so the choice is stable).
     */
    public function displayNameIn(?string $condominiumId, ?string $unitId = null): ?string
    {
        if ($condominiumId === null) {
            return $this->full_name;
        }

        $named = $this->memberships
            ->where('condominium_id', $condominiumId)
            ->whereNotNull('display_name')
            ->sortBy([['created_at', 'asc'], ['id', 'asc']]);

        $membership = ($unitId !== null ? $named->firstWhere('unit_id', $unitId) : null) ?? $named->first();

        return $membership?->display_name ?? $this->full_name;
    }

    public function hasRoleInCondominium(string $role, string $condominiumId): bool
    {
        return $this->memberships()
            ->where('condominium_id', $condominiumId)
            ->where('role', $role)
            ->where('is_active', true)
            ->exists();
    }
}
