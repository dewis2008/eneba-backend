<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SellerStatus;
use App\Http\Resources\SellerResource;
use App\Models\Seller;
use App\Models\User;
use App\Support\CatalogFilters;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SellerController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            ...CatalogFilters::RULES,
            'status' => ['sometimes', 'required', Rule::enum(SellerStatus::class)],
        ]);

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

    public function store(Request $request): SellerResource
    {
        return $this->saveSeller($request, new Seller);
    }

    public function update(Request $request, string $seller): SellerResource
    {
        return $this->saveSeller($request, Seller::findOrFail($seller));
    }

    public function destroy(string $seller): Response
    {
        $record = Seller::findOrFail($seller);
        Seller::whereKey($record->id)->where('status', '!=', SellerStatus::Archived)->update(['status' => SellerStatus::Archived]);

        return response()->noContent();
    }

    private function saveSeller(Request $request, Seller $seller): SellerResource
    {
        $required = $seller->exists ? ['sometimes', 'required'] : ['required'];
        $ownerIdRule = is_string($request->input('owner_user_id')) ? 'integer' : 'integer:strict';
        $fields = $request->validate([
            'owner_user_id' => $seller->exists ? ['missing'] : ['required', $ownerIdRule, Rule::exists(User::class, 'id')],
            'display_name' => [...$required, 'string', 'max:150'],
            'slug' => [...$required, 'alpha_dash:ascii', 'lowercase', 'max:180', Rule::unique(Seller::class)->ignore($seller->id)],
            'status' => ['sometimes', 'required', Rule::enum(SellerStatus::class)->only([SellerStatus::Pending, SellerStatus::Active, SellerStatus::Suspended])],
        ]);

        if (! $seller->exists) {
            $seller->owner_user_id = (int) $fields['owner_user_id'];
        }

        try {
            $seller->fill(Arr::except($fields, 'owner_user_id'))->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => __('validation.unique', ['attribute' => 'slug'])]);
        }

        return new SellerResource($seller);
    }
}
