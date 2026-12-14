<?php

namespace App\Policies;

use App\Models\Cart;
use App\Models\Order;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class BuyerResourcePolicy
{
    public function pay(User $user, Order $order): Response
    {
        return $this->ownerAccess($user, $order);
    }

    public function revealKey(User $user, Order $order): Response
    {
        return $this->ownerAccess($user, $order);
    }

    public function refund(User $user, Order $order): Response
    {
        return $user->is_admin ? Response::allow() : Response::denyAsNotFound();
    }

    public function view(User $user, Cart|Order $resource): Response
    {
        // Allow the buyer or an administrator to read the record and hide it from others //
        return $user->is_admin || $user->id === $resource->user_id
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    private function ownerAccess(User $user, Order $order): Response
    {
        return $user->id === $order->user_id ? Response::allow() : Response::denyAsNotFound();
    }
}
