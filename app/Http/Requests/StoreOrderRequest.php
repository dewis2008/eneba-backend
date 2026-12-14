<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreOrderRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        // Take the idempotency key from the header before validating the request //
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    // Require a printable ASCII key without spaces and a bounded quote token //
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'regex:/\A[\x21-\x7E]{1,128}\z/'],
            'quote_token' => ['required', 'string', 'max:65536'],
        ];
    }
}
