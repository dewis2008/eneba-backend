<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SellerStatus;
use App\Http\Requests\Admin\ListSellersRequest;
use App\Http\Requests\Admin\StoreSellerRequest;
use App\Http\Requests\Admin\UpdateSellerRequest;
use App\Http\Resources\SellerResource;
use App\Models\Seller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class SellerController
{
    public function index(ListSellersRequest $request): AnonymousResourceCollection
    {
        // Get validated filters //
        $filters = $request->validated();

        // Start the seller query //
        $sellers = Seller::query();

        // Search seller names and slugs //
        if (isset($filters['q'])) {
            $sellers->search($filters['q']);
        }

        // Filter by seller status when provided //
        if (isset($filters['status'])) {
            $sellers->where('status', $filters['status']);
        }

        // Keep the filters in pagination links and use the ID to break name ties //
        return SellerResource::collection(
            $sellers
                ->orderBy('display_name')
                ->orderBy('id')
                ->paginate((int) ($filters['per_page'] ?? 20))
                ->appends($filters)
        );
    }

    // Use route model binding to return one seller //
    public function show(Seller $seller): SellerResource
    {
        return new SellerResource($seller);
    }

    public function store(StoreSellerRequest $request): SellerResource
    {
        // Get the validated seller fields //
        $fields = $request->validated();

        // Assign the owner separately from the mass-assignable fields //
        $seller = new Seller;
        $seller->owner_user_id = (int) $fields['owner_user_id'];

        return $this->saveSeller(
            $seller,
            Arr::except($fields, 'owner_user_id')
        );
    }

    public function update(UpdateSellerRequest $request): SellerResource
    {
        // Use the seller resolved after admin authorization //
        return $this->saveSeller(
            $request->seller(),
            $request->validated()
        );
    }

    public function destroy(Seller $seller): Response
    {
        // Archive the seller in one conditional update to preserve its history //
        Seller::query()
            ->whereKey($seller->getKey())
            ->where('status', '!=', SellerStatus::Archived)
            ->update([
                'status' => SellerStatus::Archived,
            ]);

        // Return a 204 response without a body //
        return response()->noContent();
    }

    private function saveSeller(
        Seller $seller,
        array $fields
    ): SellerResource {
        try {
            $seller->fill($fields)->save();
        } catch (UniqueConstraintViolationException) {
            // Return the same slug validation error if another write wins the race //
            throw ValidationException::withMessages([
                'slug' => __('validation.unique', [
                    'attribute' => 'slug',
                ]),
            ]);
        }

        return new SellerResource($seller);
    }
}
