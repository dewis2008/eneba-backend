<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreRefundRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        // Validate the caller's header alongside the requested refund lines //
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    public function rules(): array
    {
        // Require distinct order lines and allow the amount to be omitted for a remaining balance refund //
        return [
            'idempotency_key' => ['required', 'string', 'regex:/\A[\x21-\x7E]{1,128}\z/'],
            'reason' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'items.*' => ['required', 'array:order_item_id,amount_minor'],
            'items.*.order_item_id' => ['required', 'integer:strict', 'min:1', 'distinct'],
            'items.*.amount_minor' => ['sometimes', 'required', 'integer:strict', 'between:1,99999999'],
        ];
    }
}
