<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\ContentPillar;
use App\Models\User;
use App\Policies\Concerns\AuthorizesClientContent;

class ContentPillarPolicy
{
    use AuthorizesClientContent;

    public function viewAny(User $user, Client $client): bool
    {
        return $user->hasPermission('delivery.pillars.view', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function create(User $user, Client $client): bool
    {
        return $user->hasPermission('delivery.pillars.create', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function update(User $user, ContentPillar $pillar): bool
    {
        return $user->hasPermission('delivery.pillars.update', $pillar->client->workspace_id) && $user->canAccessClient($pillar->client->id, $pillar->client->workspace_id);
    }

    public function delete(User $user, ContentPillar $pillar): bool
    {
        return $user->hasPermission('delivery.pillars.delete', $pillar->client->workspace_id) && $user->canAccessClient($pillar->client->id, $pillar->client->workspace_id);
    }
}
