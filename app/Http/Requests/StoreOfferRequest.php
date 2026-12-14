<?php

namespace App\Http\Requests;

class StoreOfferRequest extends OfferRequest
{
    public function rules(): array
    {
        return $this->offerRules(creating: true);
    }
}
