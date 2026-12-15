<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HomepageBlock extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['product_slugs' => 'array'];
    }
}
