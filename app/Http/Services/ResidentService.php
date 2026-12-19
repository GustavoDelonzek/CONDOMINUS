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
 * the E.164 phone, and may live in other units or condominiums. So the
 * syndic edits the link freely, but the name and phone of the person only
 * when no other condominium knows them; an existing person keeps the name
 * already registered. Deactivating keeps the row (with ends_at) as history.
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

    public function getAll(array $filters): LengthAwarePaginator
    {
        $query = $this->filteredQuery($filters)->with(['user', 'unit.block']);

        if ($status = data_get($filters, 'status')) {
            $query->where('memberships.is_active', $status === 'active');
        }

        return $query
            ->orderBy(User::select('full_name')->whereColumn('users.id', 'memberships.user_id'))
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
     * whether the phone already belonged to someone (whose name is kept).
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
                [$user, $existed] = $this->findOrCreateUser($phone, $data['full_name']);
                $unitId = $isResident ? $data['unit_id'] : null;

                if ($this->activeLink($user->id, $condominiumId, $unitId)) {
                    throw ValidationException::withMessages(['phone' => self::ALREADY_LINKED]);
                }

                $membership = Membership::create([
                    'user_id' => $user->id,
                    'condominium_id' => $condominiumId,
                    'unit_id' => $unitId,
                    'role' => $role,
                    'relationship' => $isResident ? ($data['relationship'] ?? null) : null,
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
                $this->updatePerson($resident, $data, $phone);
                $this->updateLink($resident, $data);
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
     * The person with this phone, or a new one with this name.
     *
     * @return array{0: User, 1: bool} the user and whether it already existed
     */
    public function findOrCreateUser(string $phone, string $fullName): array
    {
        $user = User::withTrashed()->where('phone_number', $phone)->first();

        if ($user) {
            if ($user->trashed()) {
                $user->restore();
            }

            if (blank($user->full_name)) {
                $user->update(['full_name' => $fullName]);
            }

            return [$user, true];
        }

        $user = User::createOrFirst(['phone_number' => $phone], ['full_name' => $fullName]);

        return [$user, ! $user->wasRecentlyCreated];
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
     * Name and phone belong to the person, shared by every condominium that
     * knows them: only changed when this condominium is the only one.
     */
    private function updatePerson(Membership $resident, array $data, ?string $phone): void
    {
        $user = User::whereKey($resident->user_id)->lockForUpdate()->firstOrFail();
        $changes = [];

        if (array_key_exists('full_name', $data) && $data['full_name'] !== $user->full_name) {
            $changes['full_name'] = $data['full_name'];
        }

        if ($phone !== null && $phone !== $user->phone_number) {
            if (User::withTrashed()->where('phone_number', $phone)->exists()) {
                throw ValidationException::withMessages(['phone' => 'Este telefone já está cadastrado para outra pessoa.']);
            }

            // The WhatsApp ids were of the old number (#38).
            $changes += ['phone_number' => $phone, 'wa_jid' => null, 'chat_lid' => null];
        }

        if ($changes === []) {
            return;
        }

        $sharedWithOtherCondominium = Membership::where('user_id', $user->id)
            ->where('condominium_id', '!=', $resident->condominium_id)
            ->exists();

        if ($sharedWithOtherCondominium) {
            throw ValidationException::withMessages([
                array_key_exists('full_name', $changes) ? 'full_name' : 'phone' => 'O nome e o telefone desta pessoa não podem ser alterados por este condomínio.',
            ]);
        }

        $user->update($changes);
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
                $query->whereHas('user', fn (Builder $user) => $user->where('full_name', 'ilike', $like))
                    ->orWhereHas('unit', fn (Builder $unit) => $unit->where('number', 'ilike', $like)
                        ->orWhereHas('block', fn (Builder $block) => $block->where('name', 'ilike', $like)));
            });
        }

        return $query;
    }
}
