<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\User;
use App\Models\Workspace;

class ClientDocumentPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function viewAny(User $user, Workspace $workspace): bool
    {
        return $user->hasPermission('operations.documents.view', $workspace);
    }

    public function view(User $user, ClientDocument $document): bool
    {
        return $user->hasPermission('operations.documents.view', $document->workspace_id) && $user->canAccessClient($document->client_id, $document->workspace_id);
    }

    public function create(User $user, Client $client): bool
    {
        return $user->hasPermission('operations.documents.upload', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function update(User $user, ClientDocument $document): bool
    {
        return $user->hasPermission('operations.documents.update', $document->workspace_id) && $user->canAccessClient($document->client_id, $document->workspace_id);
    }

    public function delete(User $user, ClientDocument $document): bool
    {
        return $user->hasPermission('operations.documents.delete', $document->workspace_id) && $user->canAccessClient($document->client_id, $document->workspace_id);
    }

    public function link(User $user, Client $client): bool
    {
        return $user->hasPermission('operations.documents.link', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function download(User $user, ClientDocument $document): bool
    {
        return $this->view($user, $document) && $user->hasPermission('operations.documents.download', $document->workspace_id);
    }
}
