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
        // Allow administrators to read seller records across owners //
        if ($user->is_admin) {
            return Response::allow();
        }

        return $this->ownerAccess($user, $resource);
    }

    // Require ownership for offer management, including for administrators //
    public function manageOffers(User $user, Seller|Offer $resource): Response
    {
        return $this->ownerAccess($user, $resource);
    }

    public function listOrders(User $user, Seller $seller): Response
    {
        return $this->ownerAccess($user, $seller);
    }

    public function manageTransfers(User $user, Seller $seller): Response
    {
        return $this->ownerAccess($user, $seller);
    }

    private function ownerAccess(User $user, Seller|Offer|SellerOrder $resource): Response
    {
        // Check the owner directly for sellers and through the seller relation for their records //
        $ownsSeller = $resource instanceof Seller
            ? $user->id === $resource->owner_user_id
            : $resource->seller()->where('owner_user_id', $user->id)->exists();

        return $ownsSeller
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
