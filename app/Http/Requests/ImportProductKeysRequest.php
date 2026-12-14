<?php

namespace App\Http\Requests;

use App\Services\ProductKeyCsv;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ImportProductKeysRequest extends FormRequest
{
    /** @var array<int, string|null> */
    private array $rows = [];

    public function rules(): array
    {
        return ['file' => ['required', 'file', 'max:1024']];
    }

    public function after(ProductKeyCsv $csv): array
    {
        return [
            function (Validator $validator) use ($csv): void {
                // Parse the CSV only after the upload passes file validation //
                if ($validator->errors()->isEmpty()) {
                    $this->rows = $csv->read($validator->validated()['file']);
                }
            },
        ];
    }

    /** @return array<int, string|null> */
    public function rows(): array
    {
        return $this->rows;
    }
}
