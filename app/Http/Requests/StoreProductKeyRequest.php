<?php

namespace App\Http\Requests;

use App\Services\ProductKeyInventory;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductKeyRequest extends FormRequest
{
    public function validationData(): array
    {
        // Read the key from the body so query parameters cannot supply inventory //
        $key = $this->isJson() ? $this->json('key') : $this->post('key');

        // Apply the same key checks used by CSV imports //
        return ['key' => ProductKeyInventory::keyValue($key)];
    }

    public function rules(): array
    {
        return ['key' => ['required']];
    }

    public function messages(): array
    {
        return ['key.required' => 'Enter a key of up to 255 bytes without control characters.'];
    }
}
