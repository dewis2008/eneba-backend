<?php

namespace App\Http\Requests;

use App\Support\CatalogFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class ListFinancialRecordsRequest extends FormRequest
{
    public function rules(): array
    {
        // Allow payment filtering only on record types linked directly to a payment //
        $parameters = Arr::only(CatalogFilters::RULES, ['page', 'per_page']);
        if ($this->route('record')?->supportsPaymentFilter()) {
            $parameters['payment_id'] = ['sometimes', 'integer', 'min:1'];
        }

        return $parameters;
    }
}
