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

        $seller = $resource instanceof Seller ? $resource : $resource->seller;

        return $user->id === $seller->owner_user_id
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
