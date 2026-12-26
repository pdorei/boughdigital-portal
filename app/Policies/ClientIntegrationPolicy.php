<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\ClientIntegration;
use App\Models\User;

/**
 * Anyone who can see the client can see integration status. Because they hold
 * credentials, only workspace admins may add, change or remove integrations.
 */
class ClientIntegrationPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function viewAny(User $user, Client $client): bool
    {
        return $user->hasPermission('operations.integrations.view', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function view(User $user, ClientIntegration $integration): bool
    {
        return $user->hasPermission('operations.integrations.view', $integration->client->workspace_id) && $user->canAccessClient($integration->client->id, $integration->client->workspace_id);
    }

    public function create(User $user, Client $client): bool
    {
        return $user->hasPermission('operations.integrations.create', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function update(User $user, ClientIntegration $integration): bool
    {
        return $user->hasPermission('operations.integrations.update', $integration->client->workspace_id) && $user->canAccessClient($integration->client->id, $integration->client->workspace_id);
    }

    public function delete(User $user, ClientIntegration $integration): bool
    {
        return $user->hasPermission('operations.integrations.delete', $integration->client->workspace_id) && $user->canAccessClient($integration->client->id, $integration->client->workspace_id);
    }

    public function disconnect(User $user, ClientIntegration $integration): bool
    {
        return $this->view($user, $integration) && $user->hasPermission('operations.integrations.disconnect', $integration->client->workspace_id);
    }
}
