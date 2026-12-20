<?php

namespace App\Http\Controllers;

use App\Http\Requests\FilterBlockRequest;
use App\Http\Requests\StoreBlockRequest;
use App\Http\Requests\UpdateBlockRequest;
use App\Http\Resources\BlockResource;
use App\Http\Services\BlockService;
use App\Models\Block;
use App\Tenancy\TenantContext;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BlockController extends Controller
{
    public function __construct(
        private readonly BlockService $blockService
    ) {}

    public function index(FilterBlockRequest $request): AnonymousResourceCollection
    {
        return BlockResource::collection(
            $this->blockService->getAllBlocksByCondominiumId($request->validated())
        );
    }

    public function store(StoreBlockRequest $request): BlockResource
    {
        // Laravel answers 201 for a model created in this request.
        /** @status 201 */
        return BlockResource::make(
            $this->blockService->createBlockInCondominium($request->validated())
        );
    }

    public function show(Block $block): BlockResource
    {
        // Another condominium's block is not found by the binding (#45).
        return BlockResource::make($block);
    }

    public function update(UpdateBlockRequest $request, Block $block): BlockResource
    {
        return BlockResource::make(
            $this->blockService->updateBlock($block, $request->validated())
        );
    }

    public function destroy(Block $block): void
    {
        $this->blockService->deleteBlock($block, app(TenantContext::class)->membership());
    }
}
