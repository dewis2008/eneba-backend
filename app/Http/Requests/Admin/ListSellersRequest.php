<?php

namespace App\Http\Requests\Admin;

use App\Enums\SellerStatus;
use App\Support\CatalogFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSellersRequest extends FormRequest
{
    // Accept the shared search and pagination filters plus the seller status //
    public function rules(): array
    {
        return [
            ...CatalogFilters::RULES,
            'status' => ['sometimes', 'required', Rule::enum(SellerStatus::class)],
        ];
    }
}
