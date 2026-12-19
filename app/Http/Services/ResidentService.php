<?php

namespace App\Http\Services;

use App\Http\Enums\EnumRoleUser;
use App\Models\Membership;
use App\Models\User;
use App\Support\ListingFilters;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Residents and porters of a condominium, registered by the syndic (#15).
 *
 * A "resident" here is a membership: the person (User) is global, found by
 * the E.164 phone, and may live in other units or condominiums. The name the
 * syndic types goes in the membership (display_name), so a condominium never
 * sees the name another one gave. The phone and the person's own name are
 * edited only for someone who is just a resident or porter here. Deactivating
 * keeps the row (with ends_at) as history; coming back makes a new row.
 */
class ResidentService
{
    /** Roles managed in this screen; syndic and company admin are not. */
    public const ROLES = [EnumRoleUser::RESIDENT->value, EnumRoleUser::PORTER->value];

    public const VALIDATION_MESSAGES = [
        'unit_id.required' => 'Informe a unidade do morador.',
        'unit_id.exists' => 'Unidade não encontrada neste condomínio.',
        'unit_id.prohibited' => 'Porteiro não tem unidade.',
        'relationship.prohibited' => 'O vínculo com a unidade vale só para morador.',
    ];

    public const ALREADY_LINKED = 'Esta pessoa já tem um cadastro ativo nesta unidade.';

    public const PHONE_UNAVAILABLE = 'Este telefone não pode ser usado neste cadastro.';

    public const NOT_MOBILE = 'Este número não parece ser de celular. Confira se ele tem WhatsApp.';

    /** The name shown for a membership: the condominium's, else the person's. */
    private const NAME_SQL = 'COALESCE(memberships.display_name, (SELECT users.full_name FROM users WHERE users.id = memberships.user_id))';

    public function getAll(array $filters): LengthAwarePaginator
    {
        $query = $this->filteredQuery($filters)->with(['user', 'unit.block']);

        if ($status = data_get($filters, 'status')) {
            $query->where('memberships.is_active', $status === 'active');
        }

        return $query
            ->orderByRaw(self::NAME_SQL)
            ->orderBy('memberships.id')
            ->paginate((int) data_get($filters, 'per_page', 15));
    }

    /**
     * Residents per status for the tabs, with the other filters applied.
     *
     * @return array{active: int, inactive: int}
     */
    public function countsByStatus(array $filters): array
    {
        $counts = $this->filteredQuery($filters)->toBase()
            ->selectRaw("CASE WHEN memberships.is_active THEN 'active' ELSE 'inactive' END AS status, count(*) AS aggregate")
            ->groupByRaw('1')
            ->pluck('aggregate', 'status');

        return [
            'active' => (int) ($counts['active'] ?? 0),
            'inactive' => (int) ($counts['inactive'] ?? 0),
        ];
    }

    public function show(Membership $resident, Membership $current): Membership
    {
        $this->authorize($resident, $current);

        return $resident->load(['user', 'unit.block']);
    }

    /**
     * Register a person in the condominium. Returns the membership and
     * whether the person already had a link in this condominium (another
     * unit, or as porter). Whether the phone is known elsewhere is not told.
     *
     * @return array{0: Membership, 1: bool}
     */
    public function create(array $data): array
    {
        $condominiumId = data_get($data, 'membership')->condominium_id;
        $phone = $this->normalizePhone($data['phone']);
        $role = $data['role'] ?? EnumRoleUser::RESIDENT->value;
        $isResident = $role === EnumRoleUser::RESIDENT->value;

        try {
            [$membership, $existed] = DB::transaction(function () use ($data, $condominiumId, $phone, $role, $isResident) {
                $user = $this->findOrCreateUser($phone, $data['full_name']);
                $unitId = $isResident ? $data['unit_id'] : null;

                if ($this->activeLink($user->id, $condominiumId, $unitId)) {
                    throw ValidationException::withMessages(['phone' => self::ALREADY_LINKED]);
                }

                $existed = Membership::where('user_id', $user->id)->where('condominium_id', $condominiumId)->exists();

                $membership = Membership::create([
                    'user_id' => $user->id,
                    'condominium_id' => $condominiumId,
                    'unit_id' => $unitId,
                    'role' => $role,
                    'relationship' => $isResident ? ($data['relationship'] ?? null) : null,
                    'display_name' => $data['full_name'],
                    'is_active' => true,
                    'starts_at' => now(),
                ]);

                return [$membership, $existed];
            });
        } catch (UniqueConstraintViolationException) {
            // Two saves of the same person at once: the index has the last word.
            throw ValidationException::withMessages(['phone' => self::ALREADY_LINKED]);
        }

        return [$membership->load(['user', 'unit.block']), $existed];
    }

    public function update(Membership $resident, array $data): Membership
    {
        $current = data_get($data, 'membership');
        $this->authorize($resident, $current);

        $phone = array_key_exists('phone', $data) ? $this->normalizePhone($data['phone']) : null;

        try {
            DB::transaction(function () use ($resident, $data, $phone) {
                $resident = Membership::whereKey($resident->id)->lockForUpdate()->firstOrFail();
                $phoneChanged = $this->updatePerson($resident, $data, $phone);
                $unitBefore = $resident->unit_id;
                $this->updateLink($resident, $data);
                $this->resetOnboarding($resident, $phoneChanged, $unitBefore !== $resident->unit_id);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['unit_id' => self::ALREADY_LINKED]);
        }

        return $resident->fresh(['user', 'unit.block']);
    }

    /**
     * DELETE: the link ends, the row stays (#15).
     */
    public function deactivate(Membership $resident, Membership $current): Membership
    {
        $this->authorize($resident, $current);

        DB::transaction(function () use ($resident) {
            $resident = Membership::whereKey($resident->id)->lockForUpdate()->firstOrFail();

            if ($resident->is_active) {
                $resident->update(['is_active' => false, 'ends_at' => now()]);
            }
        });

        return $resident->fresh(['user', 'unit.block']);
    }

    /**
     * E.164 of a typed number, or a 422 on the phone field.
     */
    public function normalizePhone(string $raw): string
    {
        return Phone::normalize($raw)
            ?? throw ValidationException::withMessages(['phone' => 'Telefone inválido. Use DDD e número, ex.: (11) 98765-4321.']);
    }

    /**
     * The person with this phone, or a new one with this name. A deleted
     * person is not brought back by typing the phone (a future erasure,
     * #6, would be undone): 422.
     */
    public function findOrCreateUser(string $phone, string $fullName): User
    {
        $user = User::withTrashed()->where('phone_number', $phone)->first();

        if ($user?->trashed()) {
            throw ValidationException::withMessages(['phone' => self::PHONE_UNAVAILABLE]);
        }

        if ($user) {
            if (blank($user->full_name)) {
                $user->update(['full_name' => $fullName]);
            }

            return $user;
        }

        return User::createOrFirst(['phone_number' => $phone], ['full_name' => $fullName]);
    }

    /**
     * Whether this condominium may change the person's own name and phone:
     * only someone who is just a resident or porter here. Not a person
     * known by another condominium, nor one who logs in to the panel
     * (credentials, super admin, a management link).
     */
    public function ownsPerson(User $user, string $condominiumId): bool
    {
        if ($user->is_super_admin || filled($user->email) || filled($user->password)) {
            return false;
        }

        return ! Membership::where('user_id', $user->id)
            ->where(fn (Builder $query) => $query->where('condominium_id', '!=', $condominiumId)
                ->orWhereNotIn('role', self::ROLES))
            ->exists();
    }

    /**
     * The active link of the person with the unit (or with no unit), if any.
     */
    public function activeLink(string $userId, string $condominiumId, ?string $unitId, ?string $exceptId = null): ?Membership
    {
        return Membership::query()
            ->where('user_id', $userId)
            ->where('condominium_id', $condominiumId)
            ->where('unit_id', $unitId)
            ->where('is_active', true)
            ->when($exceptId, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->first();
    }

    /**
     * The name is the condominium's (display_name) and always editable; it
     * also goes to the person when this condominium owns them. The phone
     * identifies the person in the bot, so it changes only then. Returns
     * whether it changed.
     */
    private function updatePerson(Membership $resident, array $data, ?string $phone): bool
    {
        $user = User::whereKey($resident->user_id)->lockForUpdate()->firstOrFail();
        $owns = $this->ownsPerson($user, $resident->condominium_id);
        $changes = [];

        if (array_key_exists('full_name', $data) && $data['full_name'] !== $resident->displayName()) {
            $resident->update(['display_name' => $data['full_name']]);

            if ($owns) {
                $changes['full_name'] = $data['full_name'];
            }
        }

        if ($phone !== null && $phone !== $user->phone_number) {
            if (! $owns) {
                throw ValidationException::withMessages(['phone' => 'O telefone desta pessoa não pode ser alterado por este condomínio.']);
            }

            if (User::withTrashed()->where('phone_number', $phone)->exists()) {
                throw ValidationException::withMessages(['phone' => self::PHONE_UNAVAILABLE]);
            }

            // The WhatsApp ids were of the old number (#38).
            $changes += ['phone_number' => $phone, 'wa_jid' => null, 'chat_lid' => null];
        }

        if ($changes !== []) {
            $user->update($changes);
        }

        return array_key_exists('phone_number', $changes);
    }

    /**
     * The bot onboarding after an edit (#44). Saving the resident means the
     * syndic checked the record: a dispute ("não é minha unidade") is
     * cleared on all the person's links here and the bot asks again. A new phone may be another person, so
     * their links here start over, privacy notice included; a new unit is
     * confirmed again.
     */
    private function resetOnboarding(Membership $resident, bool $phoneChanged, bool $unitChanged): void
    {
        if ($phoneChanged) {
            Membership::where('user_id', $resident->user_id)
                ->where('condominium_id', $resident->condominium_id)
                ->update([
                    'unit_confirmed_at' => null,
                    'unit_disputed_at' => null,
                    'privacy_notice_ack_at' => null,
                    'privacy_notice_version' => null,
                ]);

            return;
        }

        // "Não" disputes every pending link of the person: saving one clears them all.
        Membership::where('user_id', $resident->user_id)
            ->where('condominium_id', $resident->condominium_id)
            ->whereNotNull('unit_disputed_at')
            ->update(['unit_disputed_at' => null]);

        if ($unitChanged) {
            $resident->update(['unit_confirmed_at' => null]);
        }
    }

    private function updateLink(Membership $resident, array $data): void
    {
        $role = $data['role'] ?? $resident->role;
        $isResident = $role === EnumRoleUser::RESIDENT->value;
        $unitId = array_key_exists('unit_id', $data) ? $data['unit_id'] : $resident->unit_id;
        $relationship = array_key_exists('relationship', $data) ? $data['relationship'] : $resident->relationship;
        $isActive = array_key_exists('status', $data) ? $data['status'] === 'active' : $resident->is_active;

        if ($isResident && ! $unitId) {
            throw ValidationException::withMessages(['unit_id' => self::VALIDATION_MESSAGES['unit_id.required']]);
        }

        if (! $isResident) {
            // A porter has no unit nor relationship with one.
            if (array_key_exists('unit_id', $data) && $data['unit_id'] !== null) {
                throw ValidationException::withMessages(['unit_id' => self::VALIDATION_MESSAGES['unit_id.prohibited']]);
            }
            $unitId = null;
            $relationship = null;
        }

        if ($isActive && $this->activeLink($resident->user_id, $resident->condominium_id, $unitId, $resident->id)) {
            throw ValidationException::withMessages(['unit_id' => self::ALREADY_LINKED]);
        }

        $changes = [
            'role' => $role,
            'unit_id' => $unitId,
            'relationship' => $relationship,
            'is_active' => $isActive,
        ];

        if ($isActive !== $resident->is_active) {
            $changes['ends_at'] = $isActive ? null : now();
        }

        $resident->update($changes);
    }

    /**
     * The panel scope: a membership of the session's condominium, and one
     * of the roles managed here (a syndic is not edited as a resident).
     */
    private function authorize(Membership $resident, Membership $current): void
    {
        if ($resident->condominium_id !== $current->condominium_id) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        if (! in_array($resident->role, self::ROLES, true)) {
            throw new NotFoundHttpException('Resident not found.');
        }
    }

    /**
     * The condominium of the session and the filters, except status.
     */
    private function filteredQuery(array $filters): Builder
    {
        $condominiumId = data_get($filters, 'membership')->condominium_id;

        $query = Membership::query()
            ->where('memberships.condominium_id', $condominiumId)
            ->whereIn('memberships.role', self::ROLES);

        foreach (['role', 'relationship', 'unit_id'] as $field) {
            if ($value = data_get($filters, $field)) {
                $query->where("memberships.{$field}", $value);
            }
        }

        if ($blockId = data_get($filters, 'block_id')) {
            $query->whereHas('unit', fn (Builder $unit) => $unit->where('block_id', $blockId));
        }

        if (($search = trim((string) data_get($filters, 'search'))) !== '') {
            $like = ListingFilters::contains($search);

            $query->where(function (Builder $query) use ($like) {
                $query->whereRaw(self::NAME_SQL.' ilike ?', [$like])
                    ->orWhereHas('unit', fn (Builder $unit) => $unit->where('number', 'ilike', $like)
                        ->orWhereHas('block', fn (Builder $block) => $block->where('name', 'ilike', $like)));
            });
        }

        return $query;
    }
}
