<?php

namespace App\Policies;

use App\Models\OrderReview;
use App\Models\User;

class OrderReviewPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_admin && $user->is_active;
    }

    public function update(User $user, OrderReview $orderReview): bool
    {
        return $user->is_admin && $user->is_active;
    }
}
