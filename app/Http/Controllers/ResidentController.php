<?php

namespace App\Http\Controllers;

use App\Http\Requests\FilterResidentRequest;
use App\Http\Requests\ImportResidentsRequest;
use App\Http\Requests\StoreResidentRequest;
use App\Http\Requests\UpdateResidentRequest;
use App\Http\Resources\ResidentResource;
use App\Http\Services\ResidentService;
use App\Models\Membership;
use App\Services\Residents\ResidentImporter;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Residents and porters of the condominium, for the syndic (#15).
 * {resident} is a membership id.
 */
class ResidentController extends Controller
{
    public function __construct(
        private readonly ResidentService $residentService,
        private readonly ResidentImporter $importer,
    ) {}

    public function index(FilterResidentRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        // Phones masked in the list; meta.counts for the status tabs.
        return ResidentResource::collection($this->residentService->getAll($filters))
            ->additional(['meta' => ['counts' => $this->residentService->countsByStatus($filters)]]);
    }

    public function store(StoreResidentRequest $request): JsonResponse
    {
        [$membership, $userExisted] = $this->residentService->create($request->validated());

        // user_already_existed: the person already had a link in this
        // condominium. Whether the phone is known elsewhere is not told.
        return ResidentResource::make($membership)->withFullPhone()
            ->additional(['meta' => [
                'user_already_existed' => $userExisted,
                'notice' => $userExisted ? 'Esta pessoa já tinha cadastro neste condomínio: foi criado mais um vínculo.' : null,
                'phone_warning' => Phone::isMobile($membership->user->phone_number) ? null : ResidentService::NOT_MOBILE,
            ]])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Membership $resident): ResidentResource
    {
        return ResidentResource::make(
            $this->residentService->show($resident, $request->input('current_membership'))
        )->withFullPhone();
    }

    public function update(UpdateResidentRequest $request, Membership $resident): ResidentResource
    {
        return ResidentResource::make(
            $this->residentService->update($resident, $request->validated())
        )->withFullPhone();
    }

    /**
     * Deactivates: the link ends and the row stays as history.
     */
    public function destroy(Request $request, Membership $resident): ResidentResource
    {
        return ResidentResource::make(
            $this->residentService->deactivate($resident, $request->input('current_membership'))
        )->withFullPhone();
    }

    public function importPreview(ImportResidentsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->importer->preview(
            $request->file('file'),
            $request->validated()['membership']->condominium_id,
        )]);
    }

    public function importCommit(ImportResidentsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->importer->commit(
            $request->file('file'),
            $request->validated()['membership']->condominium_id,
        )]);
    }
}
