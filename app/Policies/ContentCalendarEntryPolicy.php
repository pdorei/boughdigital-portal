<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\ContentCalendarEntry;
use App\Models\User;
use App\Policies\Concerns\AuthorizesClientContent;

class ContentCalendarEntryPolicy
{
    use AuthorizesClientContent;

    public function viewAny(User $user, Client $client): bool
    {
        return $user->hasPermission('delivery.calendar.view', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function view(User $user, ContentCalendarEntry $entry): bool
    {
        return $user->hasPermission('delivery.calendar.view', $entry->client->workspace_id) && $user->canAccessClient($entry->client->id, $entry->client->workspace_id);
    }

    public function create(User $user, Client $client): bool
    {
        return $user->hasPermission('delivery.calendar.create', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function update(User $user, ContentCalendarEntry $entry): bool
    {
        return $user->hasPermission('delivery.calendar.update', $entry->client->workspace_id) && $user->canAccessClient($entry->client->id, $entry->client->workspace_id);
    }

    public function delete(User $user, ContentCalendarEntry $entry): bool
    {
        return $user->hasPermission('delivery.calendar.delete', $entry->client->workspace_id) && $user->canAccessClient($entry->client->id, $entry->client->workspace_id);
    }
}
