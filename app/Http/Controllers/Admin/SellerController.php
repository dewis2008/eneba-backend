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
        $filters = $request->validated();

        $sellers = Seller::orderBy('display_name')->orderBy('id');

        if (isset($filters['q'])) {
            $sellers->search($filters['q']);
        }

        if (isset($filters['status'])) {
            $sellers->where('status', $filters['status']);
        }

        return SellerResource::collection($sellers->paginate((int) ($filters['per_page'] ?? 20))->appends($filters));
    }

    public function show(string $seller): SellerResource
    {
        return new SellerResource(Seller::findOrFail($seller));
    }

    public function store(StoreSellerRequest $request): SellerResource
    {
        $fields = $request->validated();
        $seller = new Seller;
        $seller->owner_user_id = (int) $fields['owner_user_id'];

        return $this->saveSeller($seller, Arr::except($fields, 'owner_user_id'));
    }

    public function update(UpdateSellerRequest $request): SellerResource
    {
        return $this->saveSeller($request->seller(), $request->validated());
    }

    public function destroy(string $seller): Response
    {
        $record = Seller::findOrFail($seller);
        Seller::whereKey($record->id)->where('status', '!=', SellerStatus::Archived)->update(['status' => SellerStatus::Archived]);

        return response()->noContent();
    }

    private function saveSeller(Seller $seller, array $fields): SellerResource
    {
        try {
            $seller->fill($fields)->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => __('validation.unique', ['attribute' => 'slug'])]);
        }

        return new SellerResource($seller);
    }
}
