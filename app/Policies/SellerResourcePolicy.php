<?php

namespace App\Policies;

use App\Models\Offer;
use App\Models\Seller;
use App\Models\SellerOrder;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class SellerResourcePolicy
{
    public function view(User $user, Seller|Offer|SellerOrder $resource): Response
    {
        if ($user->is_admin) {
            return Response::allow();
        }

        return $this->ownerAccess($user, $resource);
    }

    public function manageOffers(User $user, Seller|Offer $resource): Response
    {
        return $this->ownerAccess($user, $resource);
    }

    private function ownerAccess(User $user, Seller|Offer|SellerOrder $resource): Response
    {
        $ownsSeller = $resource instanceof Seller
            ? $user->id === $resource->owner_user_id
            : $resource->seller()->where('owner_user_id', $user->id)->exists();

        return $ownsSeller
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
