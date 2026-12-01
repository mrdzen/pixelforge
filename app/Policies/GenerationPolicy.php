<?php

namespace App\Policies;

use App\Models\User;

/**
 * Any signed-in user may list their own generations and create new ones. There is
 * no route that addresses a single generation, so there is no view/update/delete
 * ability; the index query is scoped to the user.
 */
class GenerationPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }
}
