<?php

namespace App\Http\Requests\Admin;

use App\Enums\SellerStatus;
use App\Models\Seller;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSellerRequest extends FormRequest
{
    private ?Seller $seller = null;

    public function rules(): array
    {
        $seller = $this->seller();

        return [
            'owner_user_id' => ['missing'],
            'display_name' => ['sometimes', 'required', 'string', 'max:150'],
            'slug' => ['sometimes', 'required', 'alpha_dash:ascii', 'lowercase', 'max:180', Rule::unique(Seller::class)->ignore($seller)],
            'status' => ['sometimes', 'required', Rule::enum(SellerStatus::class)->only([SellerStatus::Pending, SellerStatus::Active, SellerStatus::Suspended])],
        ];
    }

    public function seller(): Seller
    {
        // Resolve after the admin middleware, but before validating the payload.
        return $this->seller ??= Seller::findOrFail($this->route('seller'));
    }
}
