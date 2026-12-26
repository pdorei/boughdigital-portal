<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\User;
use App\Models\Workspace;

class ClientPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    /** Allows only the projected directory query, never the full client resource. */
    public function viewDirectory(User $user, Workspace $workspace): bool
    {
        return $user->hasPermission('workspace.directory.view', $workspace);
    }

    public function viewAny(User $user, Workspace $workspace): bool
    {
        return $user->hasPermission('workspace.clients.view', $workspace);
    }

    public function view(User $user, Client $client): bool
    {
        return $user->hasPermission('workspace.clients.view', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function create(User $user, Workspace $workspace): bool
    {
        return $user->hasPermission('workspace.clients.create', $workspace);
    }

    public function update(User $user, Client $client): bool
    {
        return $user->hasPermission('workspace.clients.update', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function delete(User $user, Client $client): bool
    {
        return $user->hasPermission('workspace.clients.delete', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }
}
