<?php

namespace App\Tenancy;

use App\Models\Membership;
use LogicException;

/**
 * The condominium of the current panel request (#45), set by
 * CheckMembership from the X-Condo-Id header and the user's link.
 * Registered as `scoped`: one per request (and per queued job).
 *
 * Models with BelongsToCondominium filter by it, so the route binding of
 * a record of another condominium answers 404. With no context (bot,
 * queue, console), nothing is filtered: the bot finds the condominium by
 * the WhatsApp instance and filters by hand.
 */
final class TenantContext
{
    private ?Membership $membership = null;

    public function set(Membership $membership): void
    {
        $this->membership = $membership;
    }

    public function clear(): void
    {
        $this->membership = null;
    }

    public function has(): bool
    {
        return $this->membership !== null;
    }

    /** The link of the user with the condominium; for a super admin with no link, a synthetic syndic one. */
    public function membership(): Membership
    {
        return $this->membership ?? throw new LogicException('No condominium in the context: the route must be under CheckMembership.');
    }

    public function condominiumId(): ?string
    {
        return $this->membership?->condominium_id;
    }
}
