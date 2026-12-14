<?php

namespace App\Http\Controllers;

use App\Enums\ProductKeyStatus;
use App\Http\Resources\ProductKeyResource;
use App\Models\Offer;
use App\Services\ProductKeyCsv;
use App\Services\ProductKeyInventory;
use App\Support\CatalogFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductKeyController
{
    public function index(Request $request, Offer $offer): AnonymousResourceCollection
    {
        $filters = $request->validate(Arr::only(CatalogFilters::RULES, ['page', 'per_page']));
        $offer->loadCount(['keys', 'keys as available_keys_count' => fn (Builder $keys) => $keys->available()]);
        $keys = $offer->keys()->select(['id', 'status'])->orderBy('id');

        return ProductKeyResource::collection($keys->paginate((int) ($filters['per_page'] ?? 20))->appends($filters))
            ->additional(['meta' => [
                'stock' => ['total' => $offer->keys_count, 'available' => $offer->available_keys_count],
            ]]);
    }

    public function store(Request $request, Offer $offer, ProductKeyInventory $inventory): ProductKeyResource
    {
        $key = ProductKeyInventory::keyValue($request->isJson() ? $request->json('key') : $request->post('key'));

        if ($key === null) {
            throw ValidationException::withMessages(['key' => 'Enter a key of up to 255 bytes without control characters.']);
        }

        return new ProductKeyResource($inventory->store($offer, $key));
    }

    public function import(Request $request, Offer $offer, ProductKeyCsv $csv, ProductKeyInventory $inventory): JsonResponse
    {
        $fields = $request->validate(['file' => ['required', 'file', 'max:1024']]);

        return response()->json($inventory->import($offer, $csv->read($fields['file'])));
    }

    public function destroy(Offer $offer, string $key): Response
    {
        DB::transaction(function () use ($offer, $key): void {
            $record = $offer->keys()->lockForUpdate()->findOrFail($key);
            abort_if(
                $record->order_item_id !== null || ! in_array($record->status, [ProductKeyStatus::Available, ProductKeyStatus::Inactive], true),
                409,
                'Only available, unassigned keys can be deactivated.',
            );

            if ($record->status === ProductKeyStatus::Available) {
                $record->status = ProductKeyStatus::Inactive;
                $record->save();
            }
        }, attempts: 3);

        return response()->noContent();
    }
}
