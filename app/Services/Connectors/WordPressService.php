<?php

namespace App\Services\Connectors;

use App\Enums\ActivityEvent;
use App\Enums\ContentType;
use App\Enums\IntegrationProvider;
use App\Models\Article;
use App\Models\Client;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Delivery\DeliveryWorkflowService;
use App\Services\Web\PageUnavailable;
use App\Services\Web\PublicPage;
use App\Support\PieceHtml;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/** Puts an approved piece on the client's WordPress site as a draft. It is never published from here: a VA checks it, publishes it there and records the live address. */
class WordPressService
{
    public function __construct(private PublicPage $pages, private DeliveryWorkflowService $workflow, private ActivityLogger $activity) {}

    /** Whether the client's connection has what an upload needs. */
    public static function ready(Client $client): bool
    {
        $access = $client->integrations->firstWhere('provider', IntegrationProvider::WordPress)?->credentials ?? [];

        return filled($access['reference'] ?? null) && filled($access['username'] ?? null) && filled($access['app_password'] ?? null);
    }

    /** Asks the site who the saved user is. Nothing is changed there. */
    public function check(array $access): string
    {
        if (blank($access['username'] ?? null) || blank($access['app_password'] ?? null)) {
            throw new ConnectorException('Add the user name and the application password first.');
        }
        try {
            $answer = $this->pages->read($this->site($access).'/wp-json/wp/v2/users/me?context=edit', $access['username'], preg_replace('/\s+/', '', $access['app_password']));
        } catch (PageUnavailable $exception) {
            throw new ConnectorException('The site could not be checked. '.$exception->getMessage());
        }
        if (! is_int($answer['id'] ?? null)) {
            throw new ConnectorException('The site did not say who signed in. Check that its REST API is not blocked.');
        }
        if (isset($answer['capabilities']) && ! ($answer['capabilities']['edit_posts'] ?? false)) {
            throw new ConnectorException('This WordPress user may not write posts. Give it the role Author or Editor.');
        }

        return 'WordPress accepts the user name and password.';
    }

    private function site(array $access): string
    {
        return preg_replace('~/(wp-admin|wp-login\.php).*$~i', '', rtrim($access['reference'], '/'));
    }

    public function draft(Article $article, User $user): Article
    {
        abort_unless($user->can('view', $article) && in_array('publish', $this->workflow->actions($user, $article), true), 403);

        return Cache::lock("wordpress:$article->id", 60)->block(45, function () use ($article, $user) {
            $article = $article->refresh()->load('client.integrations');
            if ($article->wordpress_id) {
                throw ValidationException::withMessages(['wordpress' => 'This piece is already on the client\'s site.']);
            }
            if (! self::ready($article->client)) {
                throw ValidationException::withMessages(['wordpress' => 'Add the user name and application password to the client\'s WordPress connection first.']);
            }
            ServiceConnections::ensureLive();
            $access = $article->client->integrations->firstWhere('provider', IntegrationProvider::WordPress)->credentials;
            $site = $this->site($access);
            // Landing and category pages belong under Pages; everything else is a post. WordPress itself has no field for a meta description, so it fills an empty excerpt.
            $place = in_array($article->content_type?->value, [ContentType::LandingPage->value, ContentType::CategoryPage->value], true) ? 'pages' : 'posts';
            try {
                $answer = $this->pages->post("$site/wp-json/wp/v2/$place", array_filter([
                    'title' => $article->title, 'content' => PieceHtml::from((string) $article->content_body), 'excerpt' => (string) ($article->excerpt ?: $article->meta_description), 'slug' => $article->slug, 'status' => 'draft',
                ], fn ($value) => $value !== null && $value !== ''), $access['username'], preg_replace('/\s+/', '', $access['app_password']));
            } catch (PageUnavailable $exception) {
                throw new ConnectorException('The site could not take the draft. '.$exception->getMessage());
            }
            if (! is_int($answer['id'] ?? null) || ($answer['status'] ?? null) !== 'draft') {
                throw new ConnectorException('The site did not confirm the draft. Look there before you try again.');
            }
            $url = "$site/wp-admin/post.php?post={$answer['id']}&action=edit";
            Article::query()->whereKey($article->id)->update(['wordpress_id' => $answer['id'], 'wordpress_url' => $url]);
            $this->activity->log(ActivityEvent::WordPressDraftCreated, $article->client->workspace, $user, $article, ['title' => $article->title]);

            return $article->refresh();
        });
    }
}
