<?php

namespace App\Http\Requests;

use App\Services\ProductKeyInventory;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductKeyRequest extends FormRequest
{
    public function validationData(): array
    {
        $key = $this->isJson() ? $this->json('key') : $this->post('key');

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
