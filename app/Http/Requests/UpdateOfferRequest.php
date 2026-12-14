<?php

namespace App\Http\Requests;

use App\Enums\OfferStatus;

class UpdateOfferRequest extends OfferRequest
{
    public function authorize(): bool
    {
        // Return a conflict for archived offers before validating the patch //
        abort_if($this->route('offer')->status === OfferStatus::Archived, 409, 'Archived offers cannot be updated.');

        return true;
    }

    // Validate updates using the shared offer rules for an existing offer //
    public function rules(): array
    {
        return $this->offerRules(creating: false);
    }
}
