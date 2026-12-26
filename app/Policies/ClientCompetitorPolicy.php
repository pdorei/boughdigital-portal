<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\ClientCompetitor;
use App\Models\User;

/**
 * Competitors inherit their access from the owning client.
 */
class ClientCompetitorPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function viewAny(User $user, Client $client): bool
    {
        return $user->hasPermission('operations.competitors.view', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function view(User $user, ClientCompetitor $competitor): bool
    {
        return $user->hasPermission('operations.competitors.view', $competitor->client->workspace_id) && $user->canAccessClient($competitor->client->id, $competitor->client->workspace_id);
    }

    public function create(User $user, Client $client): bool
    {
        return $user->hasPermission('operations.competitors.create', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function update(User $user, ClientCompetitor $competitor): bool
    {
        return $user->hasPermission('operations.competitors.update', $competitor->client->workspace_id) && $user->canAccessClient($competitor->client->id, $competitor->client->workspace_id);
    }

    public function delete(User $user, ClientCompetitor $competitor): bool
    {
        return $user->hasPermission('operations.competitors.delete', $competitor->client->workspace_id) && $user->canAccessClient($competitor->client->id, $competitor->client->workspace_id);
    }
}
