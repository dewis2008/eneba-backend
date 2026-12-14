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
        // Get validated pagination filters //
        $filters = $request->validated();

        // Count stock across the whole offer independently of the current page //
        $offer->loadCount([
            'keys',
            'keys as available_keys_count' => fn (Builder $keys) => $keys->available(),
        ]);

        // Select only the fields exposed by the inventory resource //
        $keys = $offer->keys()->select(['id', 'status']);

        // Attach the stock summary to the paginated key metadata //
        return ProductKeyResource::collection(
            $keys
                ->orderBy('id')
                ->paginate((int) ($filters['per_page'] ?? 20))
                ->appends($filters)
        )->additional([
            'meta' => [
                'stock' => [
                    'total' => $offer->keys_count,
                    'available' => $offer->available_keys_count,
                ],
            ],
        ]);
    }

    public function store(
        StoreProductKeyRequest $request,
        Offer $offer,
        ProductKeyInventory $inventory,
    ): ProductKeyResource {
        // Store the validated key and return its inventory metadata //
        $key = $inventory->store($offer, $request->validated('key'));

        return new ProductKeyResource($key);
    }

    public function destroy(Offer $offer, string $key, ProductKeyInventory $inventory): Response
    {
        // Resolve and deactivate the key within this offer's inventory //
        $inventory->deactivate($offer, $key);

        return response()->noContent();
    }

    public function import(
        ImportProductKeysRequest $request,
        Offer $offer,
        ProductKeyInventory $inventory,
    ): JsonResponse {
        // Return the import summary with any rejected row numbers //
        return response()->json($inventory->import($offer, $request->rows()));
    }
}
