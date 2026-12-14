<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportProductKeysRequest;
use App\Http\Requests\ListProductKeysRequest;
use App\Http\Requests\StoreProductKeyRequest;
use App\Http\Resources\ProductKeyResource;
use App\Models\Offer;
use App\Services\ProductKeyInventory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ProductKeyController
{
    public function index(ListProductKeysRequest $request, Offer $offer): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $offer->loadCount(['keys', 'keys as available_keys_count' => fn (Builder $keys) => $keys->available()]);
        $keys = $offer->keys()->select(['id', 'status'])->orderBy('id');

        return ProductKeyResource::collection($keys->paginate((int) ($filters['per_page'] ?? 20))->appends($filters))
            ->additional(['meta' => [
                'stock' => ['total' => $offer->keys_count, 'available' => $offer->available_keys_count],
            ]]);
    }

    public function store(StoreProductKeyRequest $request, Offer $offer, ProductKeyInventory $inventory): ProductKeyResource
    {
        return new ProductKeyResource($inventory->store($offer, $request->validated('key')));
    }

    public function import(ImportProductKeysRequest $request, Offer $offer, ProductKeyInventory $inventory): JsonResponse
    {
        return response()->json($inventory->import($offer, $request->rows()));
    }

    public function destroy(Offer $offer, string $key, ProductKeyInventory $inventory): Response
    {
        $inventory->deactivate($offer, $key);

        return response()->noContent();
    }
}
