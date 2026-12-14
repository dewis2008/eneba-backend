<?php

namespace App\Http\Requests;

use App\Enums\OfferStatus;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class OfferRequest extends FormRequest
{
    public function offerAttributes(): array
    {
        $fields = $this->validated();

        // Normalize a form-style integer string before passing the price to the model //
        if (isset($fields['price_minor'])) {
            $fields['price_minor'] = (int) $fields['price_minor'];
        }

        return $fields;
    }

    protected function offerRules(bool $creating): array
    {
        // Accept integer strings from forms and use strict integers for other inputs //
        $productIdRule = is_string($this->input('product_id')) ? 'integer' : 'integer:strict';
        $priceRule = is_string($this->input('price_minor')) ? 'integer' : 'integer:strict';

        // Use the route seller and allow product selection only when creating the offer //
        return [
            'seller_id' => ['missing'],
            'product_id' => $creating ? ['required', $productIdRule, Rule::exists(Product::class, 'id')] : ['missing'],
            'price_minor' => [$creating ? 'required' : 'sometimes', $priceRule, 'min:0'],
            'currency' => ['sometimes', 'required', 'regex:/\A[A-Z]{3}\z/'],
            'status' => [
                'sometimes',
                'required',
                Rule::enum(OfferStatus::class)->only([
                    OfferStatus::Draft,
                    OfferStatus::Active,
                    OfferStatus::Paused,
                ]),
            ],
        ];
    }
}
