<?php

namespace App\Http\Requests\Admin;

use App\Enums\SellerStatus;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSellerRequest extends FormRequest
{
    // Allow form-style integer strings while rejecting booleans and floats //
    public function rules(): array
    {
        $ownerIdRule = is_string($this->input('owner_user_id')) ? 'integer' : 'integer:strict';

        return [
            'owner_user_id' => ['required', $ownerIdRule, Rule::exists(User::class, 'id')],
            'display_name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'alpha_dash:ascii', 'lowercase', 'max:180', Rule::unique(Seller::class)],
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
}
