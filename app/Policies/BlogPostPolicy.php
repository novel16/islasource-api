<?php

namespace App\Policies;

use App\Models\BlogPost;
use App\Models\User;

class BlogPostPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_admin && $user->is_active;
    }

    public function view(User $user, BlogPost $blogPost): bool
    {
        return $user->is_admin && $user->is_active;
    }

    public function create(User $user): bool
    {
        return $user->is_admin && $user->is_active;
    }

    public function update(User $user, BlogPost $blogPost): bool
    {
        return $user->is_admin && $user->is_active;
    }

    public function delete(User $user, BlogPost $blogPost): bool
    {
        return $user->is_admin && $user->is_active;
    }
}
