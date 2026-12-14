<?php

namespace App\Http\Controllers;

use App\Enums\OfferStatus;
use App\Http\Resources\OfferResource;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Seller;
use App\Support\CatalogFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SellerOfferController
{
    public function index(Request $request, Seller $seller): AnonymousResourceCollection
    {
        $filters = $request->validate([
            ...CatalogFilters::RULES,
            'product_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'required', Rule::enum(OfferStatus::class)],
        ]);

        $offers = $seller->offers()->orderBy('id');

        if (isset($filters['q'])) {
            $offers->whereHas('product', fn (Builder $product) => $product->search($filters['q']));
        }

        foreach (['product_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $offers->where($field, $filters[$field]);
            }
        }

        return OfferResource::collection($offers->paginate((int) ($filters['per_page'] ?? 20))->appends($filters));
    }

    public function store(Request $request, Seller $seller): OfferResource
    {
        $fields = $this->validated($request, creating: true);
        $offer = $seller->offers()->make(Arr::except($fields, 'product_id'));
        $offer->product()->associate((int) $fields['product_id']);
        $offer->save();

        return new OfferResource($offer);
    }

    public function update(Request $request, Offer $offer): OfferResource
    {
        return DB::transaction(function () use ($request, $offer): OfferResource {
            $record = Offer::lockForUpdate()->findOrFail($offer->id);
            abort_if($record->status === OfferStatus::Archived, 409, 'Archived offers cannot be updated.');

            $record->update($this->validated($request, creating: false));

            return new OfferResource($record);
        }, attempts: 3);
    }

    public function destroy(Offer $offer): Response
    {
        Offer::whereKey($offer->id)->where('status', '!=', OfferStatus::Archived)->update(['status' => OfferStatus::Archived]);

        return response()->noContent();
    }

    private function validated(Request $request, bool $creating): array
    {
        $productIdRule = is_string($request->input('product_id')) ? 'integer' : 'integer:strict';
        $priceRule = is_string($request->input('price_minor')) ? 'integer' : 'integer:strict';

        $fields = $request->validate([
            'seller_id' => ['missing'],
            'product_id' => $creating ? ['required', $productIdRule, Rule::exists(Product::class, 'id')] : ['missing'],
            'price_minor' => [$creating ? 'required' : 'sometimes', $priceRule, 'min:0'],
            'currency' => ['sometimes', 'required', 'regex:/\A[A-Z]{3}\z/'],
            'status' => ['sometimes', 'required', Rule::enum(OfferStatus::class)->only([OfferStatus::Draft, OfferStatus::Active, OfferStatus::Paused])],
        ]);

        if (isset($fields['price_minor'])) {
            $fields['price_minor'] = (int) $fields['price_minor'];
        }

        return $fields;
    }
}
