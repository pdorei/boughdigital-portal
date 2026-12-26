<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\User;

/**
 * Called as [ClientAiConfig::class, $client]: a client always has a
 * configuration to view or save, even before the row exists.
 */
class ClientAiConfigPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function view(User $user, Client $client): bool
    {
        return $user->hasPermission('operations.ai_config.view', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function update(User $user, Client $client): bool
    {
        return $user->hasPermission('operations.ai_config.update', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function delete(User $user, Client $client): bool
    {
        return $user->hasPermission('operations.ai_config.delete', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }
}
