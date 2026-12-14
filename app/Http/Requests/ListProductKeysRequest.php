<?php

namespace App\Http\Requests;

use App\Support\CatalogFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class ListProductKeysRequest extends FormRequest
{
    public function rules(): array
    {
        return Arr::only(CatalogFilters::RULES, ['page', 'per_page']);
    }
}
