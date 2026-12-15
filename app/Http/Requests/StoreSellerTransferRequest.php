<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSellerTransferRequest extends FormRequest
{
    public function rules(): array
    {
        // Accept form-style integer strings while rejecting booleans and floats //
        $amountRule = is_string($this->input('amount_minor')) ? 'integer' : 'integer:strict';

        return [
            'amount_minor' => ['required', $amountRule, 'min:1', 'max:99999999'],
            'currency' => ['required', 'string', 'regex:/\A[A-Za-z]{3}\z/'],
        ];
    }
}
