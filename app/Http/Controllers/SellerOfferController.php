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
        // Get validated filters //
        $filters = $request->validated();

        // Limit the query to offers owned by the route's seller //
        $offers = $seller->offers();

        // Search names and slugs through the related product //
        if (isset($filters['q'])) {
            $offers->whereHas('product', fn (Builder $product) => $product->search($filters['q']));
        }

        // Apply the exact product and status filters //
        foreach (['product_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $offers->where($field, $filters[$field]);
            }
        }

        // Return offers in stable ID order with the filters in the page links //
        return OfferResource::collection(
            $offers
                ->orderBy('id')
                ->paginate((int) ($filters['per_page'] ?? 20))
                ->appends($filters)
        );
    }

    public function store(StoreOfferRequest $request, Seller $seller): OfferResource
    {
        // Use the validated attributes with a normalized price //
        $fields = $request->offerAttributes();

        // Set the seller through the relationship and associate the validated product //
        $offer = $seller->offers()->make(Arr::except($fields, 'product_id'));
        $offer->product()->associate((int) $fields['product_id']);
        $offer->save();

        return new OfferResource($offer);
    }

    public function update(
        UpdateOfferRequest $request,
        Offer $offer,
        UpdateOffer $updateOffer,
    ): OfferResource {
        // Let the service lock and update the existing offer //
        $offer = $updateOffer->handle($offer, $request->offerAttributes());

        return new OfferResource($offer);
    }

    public function destroy(Offer $offer): Response
    {
        // Archive the offer with a conditional update to preserve its inventory and history //
        Offer::query()
            ->whereKey($offer->getKey())
            ->where('status', '!=', OfferStatus::Archived)
            ->update(['status' => OfferStatus::Archived]);

        // Return a 204 response without a body //
        return response()->noContent();
    }
}
