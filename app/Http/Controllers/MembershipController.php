<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateMembershipRequest;
use App\Http\Resources\MembershipResource;
use App\Http\Services\MembershipService;
use App\Models\Membership;

class MembershipController extends Controller
{
    public function __construct(
        private readonly MembershipService $membershipService
    ) {}

    /**
     * The syndic turns the WhatsApp warning of new occurrences on or off (#73).
     */
    public function update(UpdateMembershipRequest $request, Membership $membership): MembershipResource
    {
        $validated = $request->validated();

        return MembershipResource::make($this->membershipService->update(
            $membership,
            $validated['membership'],
            $request->user(),
            $validated,
        ));
    }
}
