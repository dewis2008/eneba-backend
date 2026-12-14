<?php

namespace App\Http\Requests;

use App\Enums\OfferStatus;

class UpdateOfferRequest extends OfferRequest
{
    public function authorize(): bool
    {
        abort_if($this->route('offer')->status === OfferStatus::Archived, 409, 'Archived offers cannot be updated.');

        return true;
    }

    public function rules(): array
    {
        return $this->offerRules(creating: false);
    }
}
