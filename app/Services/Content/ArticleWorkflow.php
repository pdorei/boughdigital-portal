<?php

namespace App\Services\Content;

use App\Enums\ArticleStatus;
use App\Enums\UserRole;
use App\Models\Article;
use App\Models\User;
use App\Services\Authorization\WorkspacePermissions;

final class ArticleWorkflow
{
    /** The UI and the write path share the same permitted destinations. */
    public static function statuses(User $user, int $workspaceId, ?Article $article): array
    {
        $current = $article?->status ?? ArticleStatus::Draft;
        // Delivery work moves through DeliveryWorkflowService only, so approvals cannot be skipped here.
        if ($article?->stage) {
            return [$current->value];
        }
        $permissions = WorkspacePermissions::abilities($user, $workspaceId);
        $admin = in_array($user->roleInWorkspace($workspaceId), [UserRole::Admin, UserRole::SuperAdmin], true);
        $allowed = [$current->value];
        foreach (ArticleStatus::cases() as $next) {
            $capability = match ($next) {
                ArticleStatus::Draft, ArticleStatus::Archived => 'review',
                ArticleStatus::Review => $current === ArticleStatus::Draft ? 'submit' : 'review',
                ArticleStatus::Approved => 'approve',
                ArticleStatus::Published => 'publish',
            };
            if (! ($permissions['delivery.articles.'.$capability] ?? false)) {
                continue;
            }
            if ($admin || match ($next) {
                ArticleStatus::Draft => in_array($current, [ArticleStatus::Review, ArticleStatus::Approved], true),
                ArticleStatus::Review => $current === ArticleStatus::Draft,
                ArticleStatus::Approved => $current === ArticleStatus::Review,
                ArticleStatus::Published => $current === ArticleStatus::Approved,
                ArticleStatus::Archived => true,
            }) {
                $allowed[] = $next->value;
            }
        }

        return array_values(array_unique($allowed));
    }

    public static function authorize(User $user, int $workspaceId, array $data, ?Article $article = null): void
    {
        if ($article?->stage) {
            foreach (['status', 'published_at', 'published_url', 'assigned_writer_id'] as $field) {
                $now = $article->{$field};
                $now = $now instanceof \BackedEnum ? $now->value : $now;
                $same = $field === 'published_at' ? (blank($data[$field] ?? null) ? $now === null : $now?->equalTo($data[$field])) : (string) ($data[$field] ?? '') === (string) $now;
                abort_if(array_key_exists($field, $data) && ! $same, 403, 'This piece is in the delivery workflow. Use its workflow actions.');
            }

            return;
        }
        if (array_key_exists('assigned_writer_id', $data)) {
            abort_unless($user->hasPermission('delivery.articles.assign', $workspaceId), 403);
        }
        if (array_key_exists('published_at', $data) || array_key_exists('published_url', $data)) {
            abort_unless($user->hasPermission('delivery.articles.publish', $workspaceId), 403);
        }
        if (isset($data['status'])) {
            abort_unless(in_array($data['status'], self::statuses($user, $workspaceId, $article), true), 403);
        }
        if (! empty($data['calendar_entry_id'])) {
            abort_unless($user->hasPermission('delivery.calendar.update', $workspaceId), 403);
        }
        if (array_key_exists('content_pillar_id', $data) && ($data['content_pillar_id'] ?? null) !== $article?->content_pillar_id) {
            abort_unless($user->hasPermission('delivery.pillars.view', $workspaceId), 403);
        }
    }
}
