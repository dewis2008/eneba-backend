<?php

namespace App\Http\Controllers;

use App\Enums\OfferStatus;
use App\Http\Requests\ListSellerOffersRequest;
use App\Http\Requests\StoreOfferRequest;
use App\Http\Requests\UpdateOfferRequest;
use App\Http\Resources\OfferResource;
use App\Models\Offer;
use App\Models\Seller;
use App\Services\UpdateOffer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;

class SellerOfferController
{
    public function index(ListSellerOffersRequest $request, Seller $seller): AnonymousResourceCollection
    {
        $filters = $request->validated();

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

    public function store(StoreOfferRequest $request, Seller $seller): OfferResource
    {
        $fields = $request->offerAttributes();
        $offer = $seller->offers()->make(Arr::except($fields, 'product_id'));
        $offer->product()->associate((int) $fields['product_id']);
        $offer->save();

        return new OfferResource($offer);
    }

    public function update(UpdateOfferRequest $request, Offer $offer, UpdateOffer $updateOffer): OfferResource
    {
        $updated = $updateOffer->handle($offer, $request->offerAttributes());

        return new OfferResource($updated);
    }

    public function destroy(Offer $offer): Response
    {
        Offer::whereKey($offer->id)->where('status', '!=', OfferStatus::Archived)->update(['status' => OfferStatus::Archived]);

        return response()->noContent();
    }
}
