<?php

namespace App\Policies;

use App\Enums\ArticleStatus;
use App\Enums\UserRole;
use App\Models\Article;
use App\Models\Client;
use App\Models\User;
use App\Policies\Concerns\AuthorizesClientContent;

class ArticlePolicy
{
    use AuthorizesClientContent;

    public function viewAny(User $user, Client $client): bool
    {
        return $user->hasPermission('delivery.articles.view', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function view(User $user, Article $article): bool
    {
        return $user->hasPermission('delivery.articles.view', $article->client->workspace_id) && $user->canAccessClient($article->client->id, $article->client->workspace_id);
    }

    public function create(User $user, Client $client): bool
    {
        return $user->hasPermission('delivery.articles.create', $client->workspace_id) && $user->canAccessClient($client->id, $client->workspace_id);
    }

    /**
     * Writers may edit the articles assigned to them.
     */
    public function update(User $user, Article $article): bool
    {
        if ($article->workspace_id !== $article->client->workspace_id ||
            ! $user->hasPermission('delivery.articles.edit', $article->workspace_id) ||
            ! $user->canAccessClient($article->client_id, $article->workspace_id)) {
            return false;
        }

        return in_array($user->roleInWorkspace($article->workspace_id), [UserRole::Admin, UserRole::TeamLeader], true)
            || ($article->assigned_writer_id === $user->id && $article->status === ArticleStatus::Draft);
    }

    public function delete(User $user, Article $article): bool
    {
        return $user->hasPermission('delivery.articles.delete', $article->client->workspace_id) && $user->canAccessClient($article->client->id, $article->client->workspace_id);
    }

    public function score(User $user, Article $article): bool
    {
        return $user->hasPermission('delivery.scores.record', $article->client->workspace_id) && $user->canAccessClient($article->client->id, $article->client->workspace_id);
    }
}
