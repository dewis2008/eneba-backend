<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateProduct
{
    public function handle(Product $product, array $fields): Product
    {
        try {
            return DB::transaction(function () use ($product, $fields): Product {
                $locked = Product::lockForUpdate()->findOrFail($product->getKey());
                $locked->fill($fields);

                if ($locked->isDirty('platform')
                    && ! Product::whereKey($locked->id)->onPlatform($locked->platform)->exists()
                    && $locked->offers()->has('keys')->exists()) {
                    abort(409, 'The platform cannot change after keys have been added.');
                }

                $locked->save();

                return $locked;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => __('validation.unique', ['attribute' => 'slug'])]);
        }
    }
}
