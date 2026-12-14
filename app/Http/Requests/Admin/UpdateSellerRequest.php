<?php

namespace App\Http\Requests\Admin;

use App\Enums\SellerStatus;
use App\Models\Seller;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSellerRequest extends FormRequest
{
    private ?Seller $seller = null;

    // Validate the patch against the existing seller so its current slug remains valid //
    public function rules(): array
    {
        $seller = $this->seller();

        return [
            // Keep the original owner when editing a seller //
            'owner_user_id' => ['missing'],
            'display_name' => ['sometimes', 'required', 'string', 'max:150'],
            'slug' => [
                'sometimes',
                'required',
                'alpha_dash:ascii',
                'lowercase',
                'max:180',
                Rule::unique(Seller::class)->ignore($seller),
            ],
            'status' => [
                'sometimes',
                'required',
                Rule::enum(SellerStatus::class)->only([
                    SellerStatus::Pending,
                    SellerStatus::Active,
                    SellerStatus::Suspended,
                ]),
            ],
        ];
    }

    public function seller(): Seller
    {
        // Resolve the seller after admin middleware and before validating the payload //
        return $this->seller ??= Seller::query()->findOrFail($this->route('seller'));
    }
}
