<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CartItemRequest extends FormRequest
{
    // Select the offer when adding a line and allow only quantity changes on update //
    public function rules(): array
    {
        return [
            'offer_id' => $this->isMethod('POST') ? ['required', 'integer:strict', 'min:1'] : ['missing'],
            'quantity' => ['required', 'integer:strict', 'between:1,100'],
        ];
    }
}
