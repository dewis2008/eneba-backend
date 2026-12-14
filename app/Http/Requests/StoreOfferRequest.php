<?php

namespace App\Http\Requests;

class StoreOfferRequest extends OfferRequest
{
    // Require the fields needed to create an offer under the route's seller //
    public function rules(): array
    {
        return $this->offerRules(creating: true);
    }
}
