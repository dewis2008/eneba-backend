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
                // Lock the product before applying the patch or checking inventory //
                $locked = Product::query()->lockForUpdate()->findOrFail($product->getKey());
                $locked->fill($fields);

                // Check platform identity using database collation and protect existing key fingerprints //
                if ($locked->isDirty('platform')
                    && ! Product::query()->whereKey($locked->id)->onPlatform($locked->platform)->exists()
                    && $locked->offers()->has('keys')->exists()) {
                    abort(409, 'The platform cannot change after keys have been added.');
                }

                $locked->save();

                return $locked;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // Map a concurrent duplicate slug to the validation error //
            throw ValidationException::withMessages([
                'slug' => __('validation.unique', [
                    'attribute' => 'slug',
                ]),
            ]);
        }
    }
}
