<?php

namespace App\Services\Delivery;

use App\Models\Article;
use App\Models\ArticleCollaboration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\TwoFactorService;
use App\Support\Tenancy\DatabaseContext;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

/**
 * Editing one piece with several people. The collaboration server only passes
 * typing between browsers: who may join, stay and save is decided here, every
 * time, from the person's current rights. See docs/collaborative-editing.md.
 */
class CollaborationService
{
    /** A ticket opens the editor for this long. Afterwards it only proves who is connected. */
    private const JOIN_SECONDS = 60;

    private const LONGEST_SESSION_HOURS = 24;

    public function __construct(private DeliveryWorkflowService $workflow, private TwoFactorService $twoFactor) {}

    public static function enabled(): bool
    {
        return filled(config('portal.collaboration.url')) && strlen((string) config('portal.collaboration.secret')) >= 32;
    }

    public static function document(Article $article): string
    {
        return "piece.$article->id";
    }

    /** A ticket for the signed-in person. It names their session, so signing out ends it. */
    public function ticket(User $user, Article $article, Request $request): string
    {
        abort_unless(self::enabled() && $article->stage, 404);

        return Crypt::encryptString(json_encode(['user' => $user->id, 'workspace' => $article->workspace_id, 'article' => $article->id, 'session' => $request->session()->getId(), 'proof' => $this->proof($user), 'at' => now()->timestamp]));
    }

    /** Someone joins: their name, whether they may type, and the text to start from. */
    public function open(string $ticket, string $document): array
    {
        return $this->as($ticket, function (User $user, Article $article) use ($document): array {
            abort_unless(hash_equals(self::document($article), $document), 403);
            $shared = ArticleCollaboration::query()->where('article_id', $article->id)->first();

            return [
                'user' => ['id' => $user->id, 'name' => $user->name], 'edit' => $user->can('update', $article),
                ...$this->text($article), 'state' => $shared?->state,
            ];
        }, joining: true) ?? abort(403, 'You cannot open this piece.');
    }

    /** Keeps the very first state. A second server or browser gets the one that already exists. */
    public function seed(string $ticket, string $state, int $revision): string
    {
        return $this->as($ticket, function (User $user, Article $article) use ($state, $revision): string {
            ArticleCollaboration::query()->insertOrIgnore(['workspace_id' => $article->workspace_id, 'article_id' => $article->id, 'state' => $state, 'revision' => $revision, 'created_at' => now(), 'updated_at' => now()]);

            return ArticleCollaboration::query()->where('article_id', $article->id)->value('state');
        }) ?? abort(403);
    }

    /**
     * What each connected person may still do, and the text when it was changed
     * outside the shared editor.
     *
     * @param  array<string, string>  $tickets
     */
    public function check(array $tickets, int $revision): array
    {
        $access = [];
        $found = null;
        foreach ($tickets as $key => $ticket) {
            $access[$key] = $this->as($ticket, function (User $user, Article $article) use (&$found): array {
                $found = $article;

                return ['view' => true, 'edit' => $user->can('update', $article)];
            }) ?? ['view' => false, 'edit' => false];
        }

        return ['access' => $access, 'stage' => $found?->stage?->value, 'text' => $found && $found->revision !== $revision ? $this->text($found) : null];
    }

    /**
     * Saves for the people who typed since the last save. Only someone who may
     * still edit can save; the usual version history and revision checks apply.
     *
     * @param  list<string>  $tickets
     * @return array{status: string, revision?: int, stage?: ?string, words?: ?int, text?: array}
     */
    public function store(array $tickets, string $title, string $body, int $revision, string $state): array
    {
        $current = null;
        foreach ($tickets as $ticket) {
            $result = $this->as($ticket, function (User $user, Article $article) use ($title, $body, $revision, $state, &$current): ?array {
                $current = $article;
                if (! $user->can('update', $article)) {
                    return null;
                }

                return DB::transaction(function () use ($user, $article, $title, $body, $revision, $state): array {
                    $article = Article::query()->with('client.workspace')->lockForUpdate()->findOrFail($article->id);
                    if ($article->revision !== $revision) {
                        return ['status' => 'changed', 'text' => $this->text($this->workflow->keepUnsaved($user, $article, $title, $body))];
                    }
                    $saved = $this->workflow->saveDraft($user, $article, $title, $body, $revision, together: true);
                    ArticleCollaboration::query()->updateOrCreate(['article_id' => $article->id], ['workspace_id' => $article->workspace_id, 'state' => $state, 'revision' => $saved->revision]);

                    return ['status' => 'saved', 'revision' => $saved->revision, 'stage' => $saved->stage?->value, 'words' => $saved->word_count];
                });
            });
            if ($result) {
                return $result;
            }
        }

        return ['status' => 'refused', 'text' => $current ? $this->text($current) : null];
    }

    /** Runs as the person on the ticket, with their current rights. Null when they no longer have any. */
    private function as(string $ticket, Closure $work, bool $joining = false): mixed
    {
        try {
            $claims = json_decode(Crypt::decryptString($ticket), true) ?: [];
        } catch (DecryptException) {
            return null;
        }
        $age = now()->timestamp - ($claims['at'] ?? 0);
        $user = User::query()->find($claims['user'] ?? null);
        if (! $user?->is_active || $age > ($joining ? self::JOIN_SECONDS : self::LONGEST_SESSION_HOURS * 3600)
            || ! hash_equals($this->proof($user), (string) $claims['proof']) || Session::getHandler()->read($claims['session']) === '') {
            return null;
        }

        return app(DatabaseContext::class)->with(['user', $user->id, $claims['workspace']], function () use ($user, $claims, $work): mixed {
            Auth::guard()->setUser($user);
            $workspace = Workspace::query()->find($claims['workspace']);
            if (! $workspace?->is_active || $this->twoFactor->isBlocked($user)) {
                return null;
            }
            $article = Article::query()->whereBelongsTo($workspace)->with('client.workspace')->find($claims['article']);

            return $article?->stage && $user->can('view', $article) ? $work($user, $article) : null;
        });
    }

    private function text(Article $article): array
    {
        return ['title' => $article->title, 'body' => (string) $article->content_body, 'revision' => $article->revision];
    }

    /** Changes with the password, so a password change ends open editors too. */
    private function proof(User $user): string
    {
        return hash_hmac('sha256', $user->id.'|'.$user->getAuthPassword(), (string) config('portal.collaboration.secret'));
    }
}
