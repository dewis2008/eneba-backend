<?php

namespace App\Http\Requests\Admin;

use App\Enums\SellerStatus;
use App\Support\CatalogFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSellersRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            ...CatalogFilters::RULES,
            'status' => ['sometimes', 'required', Rule::enum(SellerStatus::class)],
        ];
    }
}
