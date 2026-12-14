<?php

namespace App\Http\Requests;

use App\Support\CatalogFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class ListProductKeysRequest extends FormRequest
{
    // Accept pagination only for the inventory list //
    public function rules(): array
    {
        return Arr::only(CatalogFilters::RULES, ['page', 'per_page']);
    }
}
