<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSellerTransferRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'amount_minor' => ['required', 'integer', 'min:1', 'max:99999999'],
            'currency' => ['required', 'string', 'regex:/\A[A-Za-z]{3}\z/'],
        ];
    }
}
