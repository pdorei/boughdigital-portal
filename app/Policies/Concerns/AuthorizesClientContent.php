<?php

namespace App\Policies\Concerns;

use App\Models\User;

/**
 * Preserve platform access. Workspace actions require both a grant and client access.
 */
trait AuthorizesClientContent
{
    public function before(User $user): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }
}
