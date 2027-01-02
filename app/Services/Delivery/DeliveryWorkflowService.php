<?php

namespace App\Services\Delivery;

use App\Enums\ActivityEvent;
use App\Enums\ArticleStage as Stage;
use App\Enums\ContentCalendarStatus;
use App\Enums\ContentType;
use App\Enums\DeliveryScoreCategory;
use App\Enums\UserRole;
use App\Jobs\Delivery\ScoreArticle;
use App\Models\Article;
use App\Models\ArticleScore;
use App\Models\Client;
use App\Models\ContentCalendarEntry;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\WriterProfile;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\ClientReleaseService;
use App\Services\Clients\TeamLeaderService;
use App\Services\Content\ContentTypeService;
use App\Services\Messaging\OutboxService;
use App\Services\Notifications\PortalNotifier;
use App\Support\PortalLink;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only place that moves a piece through delivery. A stage is never written
 * from request data: every move names an action, checks who may take it and
 * what has to be true first, and is recorded in article_transitions.
 */
class DeliveryWorkflowService
{
    /** action => [allowed current stages, next stage] */
    private const ACTIONS = [
        'brief_ready' => [[Stage::NotStarted], Stage::BriefReady],
        'start_writing' => [[Stage::BriefReady], Stage::Writing],
        'submit' => [[Stage::Writing, Stage::Revisions], Stage::Submitted],
        'request_revisions' => [[Stage::TlEdit], Stage::Revisions],
        'send_to_client' => [[Stage::TlEdit], Stage::ClientReview],
        // Only for types without a client review. The Team Leader still scores, checks and releases the piece.
        'release' => [[Stage::TlEdit], Stage::Approved],
        'client_approve' => [[Stage::ClientReview], Stage::Approved],
        'client_changes' => [[Stage::ClientReview], Stage::Revisions],
        'deliver' => [[Stage::Approved], Stage::Delivered],
        'publish' => [[Stage::Approved, Stage::Delivered], Stage::Published],
        'reopen' => [[Stage::Approved, Stage::Delivered, Stage::Published], Stage::Revisions],
    ];

    /** What reaches a client, or speaks for one. Only the client's own Team Leader, whatever else someone may do. */
    private const LEADER_ONLY = ['send_to_client', 'release', 'client_approve', 'client_changes'];

    private const BRIEF_LABELS = ['summary' => 'summary', 'audience' => 'audience', 'tone' => 'tone of voice', 'outline' => 'outline', 'information_gain' => 'information gain', 'client_data' => 'questions for the client', 'links' => 'links and sources', 'primary_keyword' => 'main keyword', 'word_target' => 'word target', 'due_date' => 'due date'];

    private const NOTE_REQUIRED = ['request_revisions', 'client_changes', 'reopen'];

    public function __construct(
        private PortalNotifier $notifier,
        private ActivityLogger $activity,
        private OutboxService $outbox,
        private TeamLeaderService $leaders,
        private PublicationTracking $tracking,
        private ContentTypeService $types,
    ) {}

    /** The actions this person may take on the piece right now; the UI and the write path share it. */
    public function actions(User $user, Article $article): array
    {
        if (! $article->stage) {
            return $this->manages($user, $article) ? ['start'] : [];
        }

        return array_values(array_filter(array_keys(self::ACTIONS), fn (string $action) => in_array($article->stage, self::ACTIONS[$action][0], true)
            && $action !== (ContentTypeService::rulesOf($article)['client_review'] ? 'release' : 'send_to_client') && $this->mayTake($user, $article, $action)));
    }

    /** Brings a planned entry or an existing article into delivery. */
    public function start(User $user, Article $article, array $data = []): Article
    {
        return DB::transaction(function () use ($user, $article, $data) {
            $this->lockClient($article->client);
            $article = $this->lock($article);
            abort_unless($this->manages($user, $article), 403);
            if ($article->stage) {
                throw ValidationException::withMessages(['stage' => 'This piece is already in delivery.']);
            }
            if ($article->status->value !== 'draft') {
                throw ValidationException::withMessages(['stage' => 'Return the article to draft before starting delivery.']);
            }
            $article->fill(Arr::only($data, ['content_type', 'word_target', 'due_date', 'brief']));
            $this->takeRules($article);
            // Starting work shows nothing new: the client goes on seeing what they saw, and the rest waits for their Team Leader.
            $article->visible_to_client = (bool) $article->calendarEntry()->value('visible_to_client');
            $this->move($article, Stage::NotStarted, $user);
            $this->rememberBrief($article, $user);
            // Every piece in delivery has its place in the client's calendar.
            if (! $article->calendarEntry()->exists() && ! ($data['from_calendar'] ?? false)) {
                $article->calendarEntry()->make([
                    'workspace_id' => $article->workspace_id, 'client_id' => $article->client_id, 'title' => $article->title, 'target_keyword' => $article->primary_keyword, 'secondary_keywords' => $article->secondary_keywords,
                    'content_pillar_id' => $article->content_pillar_id, 'assigned_writer_id' => $article->assigned_writer_id, 'status' => ContentCalendarStatus::Planned, 'content_type' => $article->content_type ?? ContentType::Article, 'search_intent' => $article->search_intent, 'due_date' => $article->due_date,
                ])->forceFill(['source' => 'delivery'])->save();
            }
            app(ClientReleaseService::class)->requestPlan($article->client, $user, $article->calendarEntry()->pluck('id')->all());
            $article->refresh();

            return $article;
        });
    }

    public function startFromCalendar(User $user, ContentCalendarEntry $entry, array $data = []): Article
    {
        $client = $entry->client;
        abort_unless($user->hasPermission('delivery.workflow.manage', $client->workspace_id) && $this->reaches($user, $client), 403);

        return DB::transaction(function () use ($user, $entry, $data, $client) {
            $this->lockClient($client);
            $entry = ContentCalendarEntry::query()->lockForUpdate()->findOrFail($entry->id);
            if ($entry->article_id) {
                throw ValidationException::withMessages(['calendar_entry' => 'That calendar entry already has a piece.']);
            }
            $article = Article::query()->create([
                'workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'title' => $entry->title,
                'content_pillar_id' => $entry->content_pillar_id, 'primary_keyword' => $entry->target_keyword,
                'secondary_keywords' => $entry->secondary_keywords, 'search_intent' => $entry->search_intent, 'status' => 'draft',
                'content_type' => $entry->content_type, 'due_date' => $entry->due_date, 'created_by' => $user->id,
                'word_target' => $entry->word_target, 'expected_volume' => $entry->search_volume, 'meta_title' => $entry->meta_title, 'meta_description' => $entry->meta_description,
            ]);
            $entry->update(['article_id' => $article->id]);
            $article = $this->start($user, $article->setRelation('client', $client), [...$data, 'from_calendar' => true]);
            if ($entry->assigned_writer_id) {
                $this->assign($user, $article, $entry->assigned_writer_id);
            }

            return $article->refresh();
        });
    }

    public function updateBrief(User $user, Article $article, array $data, string $source = 'person', ?int $promptVersion = null): Article
    {
        return DB::transaction(function () use ($user, $article, $data, $source, $promptVersion) {
            $article = $this->lock($article);
            abort_unless($article->stage && $this->manages($user, $article), 403);
            if ($article->stage->isDone()) {
                throw ValidationException::withMessages(['brief' => 'This piece is approved. Reopen it before changing the brief.']);
            }
            // What was there before the first change of a brief from before the history existed.
            $this->rememberBrief($article);
            $article->fill(Arr::only($data, ['brief', 'word_target', 'due_date', 'content_type', 'primary_keyword', 'secondary_keywords', 'expected_volume', 'brief_doc_url', 'draft_doc_url']));
            if ($article->isDirty('content_type')) {
                $this->takeRules($article);
            }
            $article->save();
            $this->rememberBrief($article, $user, $source, $promptVersion);
            $this->activity->log(ActivityEvent::ArticleUpdated, $article->client->workspace, $user, $article, ['title' => $article->title, 'fields' => array_keys($article->getChanges())]);

            return $article;
        });
    }

    /** A brief written by Claude. One a person wrote in the meantime is only replaced when that was confirmed. */
    public function placeBrief(User $user, Article $article, array $brief, bool $replace, ?int $promptVersion): Article
    {
        return DB::transaction(function () use ($user, $article, $brief, $replace, $promptVersion) {
            $article = $this->lock($article);
            if (! $replace && ContentTypeService::writtenBrief($article)) {
                throw ValidationException::withMessages(['brief' => 'Somebody wrote a brief in the meantime. Theirs was kept.']);
            }

            return $this->updateBrief($user, $article, ['brief' => $brief], 'ai', $promptVersion);
        });
    }

    public function restoreBrief(User $user, Article $article, int $versionId): Article
    {
        return $this->updateBrief($user, $article, ['brief' => $article->briefVersions()->findOrFail($versionId)->brief]);
    }

    /** A piece keeps the rules its type has now, so a later change of the type never changes work that is under way. */
    private function takeRules(Article $article): void
    {
        $rules = $this->types->rules($article->workspace_id, $article->content_type?->value);
        $article->fill(['type_rules' => $rules, 'review_checks' => null]);
        if ($rules['brief_template']) {
            $article->brief = [...$rules['brief_template'], ...array_filter($article->brief ?? [], filled(...))];
        }
    }

    /** Puts the starting text of this type in an empty piece. */
    public function useTemplate(User $user, Article $article): Article
    {
        $template = ContentTypeService::rulesOf($article)['article_template'];
        if (blank($template) || filled($article->content_body)) {
            throw ValidationException::withMessages(['template' => blank($template) ? 'This type has no starting text.' : 'This piece already has text.']);
        }

        return $this->saveDraft($user, $article, $article->title, $template, $article->revision);
    }

    /** The Team Leader ticks what they checked in this version. New text has to be checked again. */
    public function check(User $user, Article $article, array $points): Article
    {
        return DB::transaction(function () use ($user, $article, $points) {
            $article = $this->lock($article);
            abort_unless($user->can('score', $article), 403);
            if ($problem = $this->leaders->problem($article->client)) {
                throw ValidationException::withMessages(['points' => "$problem An Admin has to choose one first."]);
            }
            abort_unless($this->leads($user, $article->client), 403, 'Only the Team Leader responsible for this client can tick the review checklist.');
            if ($article->stage !== Stage::TlEdit) {
                throw ValidationException::withMessages(['points' => 'The checklist is ticked while the piece is with the Team Leader.']);
            }
            $article->update(['review_checks' => ['revision' => $article->revision, 'points' => array_values(array_intersect(ContentTypeService::rulesOf($article)['checklist'], $points)), 'by' => $user->id, 'at' => now()->toISOString()]]);
            $this->activity->log(ActivityEvent::ArticleUpdated, $article->client->workspace, $user, $article, ['title' => $article->title, 'fields' => ['review_checks']]);

            return $article;
        });
    }

    /** @return list<string> the points the client's Team Leader of today ticked for the text as it is now */
    public static function ticked(Article $article): array
    {
        $checks = $article->review_checks ?? [];

        return ($checks['revision'] ?? null) === $article->revision && ($checks['by'] ?? null) === $article->client->team_leader_id ? $checks['points'] ?? [] : [];
    }

    public function mayRelease(User $user, Article $article): bool
    {
        return $article->stage === Stage::TlEdit && $this->mayTake($user, $article, 'send_to_client');
    }

    /** Keeps every different state of the brief. */
    private function rememberBrief(Article $article, ?User $user = null, string $source = 'person', ?int $promptVersion = null): void
    {
        $brief = array_filter($article->brief ?? [], filled(...));
        $last = $article->briefVersions()->latest('version')->first();
        if ($brief && $last?->brief != $brief) {
            $article->briefVersions()->create(['workspace_id' => $article->workspace_id, 'user_id' => $user?->id, 'version' => ($last?->version ?? 0) + 1, 'source' => $source, 'brief' => $brief, 'prompt_version_id' => $promptVersion]);
        }
    }

    /**
     * A draft written by Claude goes straight into the piece. Text a person wrote
     * is replaced only when they confirmed it and nobody wrote since; it stays in the history.
     */
    public function placeDraft(User $user, Article $article, string $body, int $baseRevision, bool $replace): Article
    {
        return DB::transaction(function () use ($user, $article, $body, $baseRevision, $replace) {
            $article = $this->lock($article);
            abort_unless($user->can('update', $article), 403);
            $written = trim(strip_tags((string) $article->content_body)) !== '';
            if ($written && (! $replace || $article->revision !== $baseRevision)) {
                throw ValidationException::withMessages(['draft' => 'Somebody wrote in this piece while the draft was being made. Their text was kept. You can copy the draft below.']);
            }
            if ($written) {
                $this->snapshot($article, $user, 'before_ai');
            }
            $article->fill(['content_body' => $body, 'word_count' => self::words($body)])->save();
            $this->snapshot($article, $user, 'ai_draft');
            if ($article->stage === Stage::BriefReady && $article->assigned_writer_id) {
                $this->move($article, Stage::Writing, $user, 'First draft written by Claude');
            }

            return $article;
        });
    }

    /** When somebody plans to place each post. The portal never posts anything itself. */
    public function planPosts(User $user, Article $article, array $dates): Article
    {
        return DB::transaction(function () use ($user, $article, $dates) {
            $article = $this->lock($article);
            abort_unless($article->stage && $this->manages($user, $article), 403);
            $article->update(['metadata' => [...$article->metadata ?? [], 'post_dates' => array_filter($dates)]]);
            $this->activity->log(ActivityEvent::ArticleUpdated, $article->client->workspace, $user, $article, ['title' => $article->title, 'fields' => ['post_dates']]);

            return $article;
        });
    }

    /** How this piece reaches the client, when that differs from what is usual for the client. */
    public function chooseDelivery(User $user, Article $article, string $method): Article
    {
        return DB::transaction(function () use ($user, $article, $method) {
            $article = $this->lock($article);
            abort_unless($article->stage && $this->manages($user, $article), 403);
            $this->allowMethod($article, $method);
            $article->update(['delivery_method' => $method]);
            $this->activity->log(ActivityEvent::ArticleUpdated, $article->client->workspace, $user, $article, ['title' => $article->title, 'fields' => ['delivery_method']]);

            return $article;
        });
    }

    /** Puts the questions of the brief to the client. The email waits for the Team Leader like any other. */
    public function askForData(User $user, Article $article, string $questions): void
    {
        abort_unless($article->stage && $this->manages($user, $article), 403);
        $contact = $article->client->contacts()->whereNotNull('email')->orderBy('id')->first();
        if (! $contact) {
            throw ValidationException::withMessages(['questions' => 'This client has no contact with an email address.']);
        }
        $this->outbox->draft($article->client, $user, [
            'to' => $contact->email, 'subject' => "Your input for \"$article->title\"",
            'body' => "Hi {$contact->name},\n\nWe are preparing \"{$article->title}\". What only you know makes it stand out. Can you help us with this?\n\n$questions\n\nRough notes are fine. Please leave out names and other personal details of your customers.\n\nThank you",
            'source' => 'delivery', 'article_id' => $article->id,
        ]);
    }

    /** The key of the email that hands this version over. Any step in between makes it another one. */
    public static function deliveryKey(Article $article): string
    {
        return "deliver:$article->id:".$article->transitions()->count();
    }

    /** The email with the finished piece really left, after the Team Leader's approval. Only now is it delivered. */
    public function emailLeft(OutboxMessage $email, ?User $actor): void
    {
        DatabaseContext::forWorkspace($email->workspace_id, fn () => DB::transaction(function () use ($email, $actor): void {
            $article = $this->lock($email->article);
            if ($article->stage === Stage::Approved && $email->source_key === self::deliveryKey($article)) {
                $article->delivered_at ??= now();
                $this->move($article, Stage::Delivered, $actor, 'The email left the outbox.');
            }
        }));
    }

    public function mayManage(User $user, Article $article): bool
    {
        return $this->manages($user, $article);
    }

    /** Assigning fixes the writer's rate for this piece, so later rate changes do not alter agreed pay. */
    public function assign(User $user, Article $article, int $writerId): Article
    {
        return DB::transaction(function () use ($user, $article, $writerId) {
            $article = $this->lock($article);
            abort_unless($article->stage && $this->manages($user, $article) && $user->hasPermission('delivery.articles.assign', $article->workspace_id), 403);
            if ($article->stage->isDone()) {
                throw ValidationException::withMessages(['writer' => 'This piece is already approved.']);
            }
            $writer = User::query()->assignableToClient($article->client)->find($writerId);
            if (! $writer) {
                throw ValidationException::withMessages(['writer' => 'Choose an active member who has access to this client.']);
            }
            $rate = WriterProfile::query()->where('workspace_id', $article->workspace_id)->where('user_id', $writer->id)->value('word_rate');
            $article->update(['assigned_writer_id' => $writer->id, 'writer_rate' => $rate, 'writer_rate_type' => $rate ? 'per_word' : null]);
            ContentCalendarEntry::query()->where('article_id', $article->id)->update(['assigned_writer_id' => $writer->id]);
            $due = $article->due_date ? ', due '.$article->due_date->format('j M') : '';
            $this->notifier->send($article->workspace_id, [$writer], 'piece.assigned', "New assignment: \"{$article->title}\"$due.", $this->path($article), "$article->id:$writer->id:".now()->timestamp);
            $this->activity->log(ActivityEvent::ArticleUpdated, $article->client->workspace, $user, $article, ['title' => $article->title, 'fields' => ['assigned_writer_id']]);

            return $article;
        });
    }

    /** @param array{note?: ?string, published_url?: ?string, delivery_method?: ?string} $data */
    public function act(User $user, Article $article, string $action, array $data = []): Article
    {
        [$from, $to] = self::ACTIONS[$action] ?? abort(404);
        $note = trim((string) ($data['note'] ?? '')) ?: null;

        $article = DB::transaction(function () use ($user, $article, $action, $data, $from, $to, $note) {
            $releases = in_array($action, ['send_to_client', 'release'], true);
            if ($releases) {
                $this->lockClient($article->client);
            }
            $article = $this->lock($article);
            $this->explainMissingLeader($user, $article, $action);
            abort_unless($article->stage && $this->mayTake($user, $article, $action), 403);
            // Checked under the lock, so two people cannot both move the same piece.
            if (! in_array($article->stage, $from, true)) {
                throw ValidationException::withMessages(['stage' => "This piece is now \"{$article->stage->label()}\". Reload to see the available steps."]);
            }
            if (in_array($action, self::NOTE_REQUIRED, true) && ! $note) {
                throw ValidationException::withMessages(['note' => 'Say what needs to change.']);
            }
            $isClient = $user->roleInWorkspace($article->workspace_id) === UserRole::Client;
            if ($action === 'client_approve' && ! $isClient && ! $note) {
                throw ValidationException::withMessages(['note' => 'Record how and when the client approved this piece.']);
            }
            $this->ensureReady($article, $action, $data);
            if ($action === 'release') {
                $note = trim("Released by the Team Leader. This type has no client review. $note");
            }

            if ($action === 'submit') {
                $this->snapshot($article, $user, 'submitted');
                $article->submitted_at = now();
            }
            // Without a client review the release is the approval that delivery, pay and invoices count from.
            if (in_array($action, ['client_approve', 'release'], true)) {
                $article->fill(['client_approved_at' => now(), 'client_approved_by' => $user->id]);
            }
            if ($action === 'reopen') {
                $article->fill(['client_approved_at' => null, 'client_approved_by' => null, 'delivered_at' => null]);
            }
            if (in_array($action, ['deliver', 'publish'], true)) {
                $article->delivered_at ??= now();
                $article->delivery_method = $data['delivery_method'] ?? $article->delivery_method;
            }
            if ($action === 'publish') {
                $article->fill(['published_url' => $data['published_url'], 'published_at' => now(), 'tracking_started_at' => now()]);
            }
            // The writer finds what to change with the other comments, and can tick it off there.
            if (in_array($action, ['client_changes', 'request_revisions'], true)) {
                $article->comments()->create(['workspace_id' => $article->workspace_id, 'user_id' => $user->id, 'body' => $note, 'from_client' => $isClient]);
            }
            if ($releases) {
                app(ClientReleaseService::class)->showPiece($article);
            }
            $this->move($article, $to, $user, $note);
            if ($releases) {
                app(ClientReleaseService::class)->settlePlan($article->client);
            }
            if ($action === 'submit') {
                $this->move($article, Stage::AiCheck, null, 'Checking quality');
            }
            $this->afterMove($user, $article, $action, $note);

            return $article;
        });

        if ($action === 'publish') {
            $this->tracking->start($article, $user);
        }
        if ($action === 'submit' && ! ContentTypeService::rulesOf($article)['ai_check']) {
            $this->finishAiCheck($article, $article->revision, null, 'this type is set up without it.');
        } elseif ($action === 'submit') {
            ScoreArticle::dispatch($article->workspace_id, $article->id, $article->revision);
        }

        return $article->refresh();
    }

    /** Called by the scoring job. Without an AI score the piece still reaches the Team Leader, marked as unscored. */
    public function finishAiCheck(Article $article, int $revision, ?array $result, ?string $reason = null): void
    {
        DB::transaction(function () use ($article, $revision, $result, $reason) {
            $article = $this->lock($article);
            if ($article->stage !== Stage::AiCheck || $article->revision !== $revision) {
                return;
            }
            $stored = $result ? $this->storeScore($article, null, 'ai', $result['categories'], $result['notes'] ?? null, $result['details'] ?? null, $result['prompt_version_id'] ?? null) : null;
            $this->move($article, Stage::TlEdit, null, $result ? null : "AI check not run: $reason");
            $score = $stored ? "AI score {$stored->overall_score}." : 'No AI score.';
            $leader = ($person = $this->leaders->for($article->client)) ? [$person] : $this->notifier->managers($article->workspace_id);
            $this->notifier->send($article->workspace_id, $leader, 'piece.submitted', "\"{$article->title}\" is ready for your edit. $score", $this->path($article), "$article->id:$revision");
        });
    }

    /** An AI score somebody asked for while the piece is with the Team Leader. It moves nothing. */
    public function addAiScore(Article $article, int $revision, array $result): void
    {
        DB::transaction(function () use ($article, $revision, $result) {
            $article = $this->lock($article);
            if ($article->revision === $revision && in_array($article->stage, [Stage::TlEdit, Stage::Revisions], true)) {
                $this->storeScore($article, null, 'ai', $result['categories'], $result['notes'] ?? null, $result['details'] ?? null, $result['prompt_version_id'] ?? null);
            }
        });
    }

    /** Scores this version again, for example after the Team Leader's own edits. */
    public function requestAiScore(User $user, Article $article): void
    {
        abort_unless($this->manages($user, $article) && $user->hasPermission('delivery.scores.view', $article->workspace_id), 403);
        if (! in_array($article->stage, [Stage::TlEdit, Stage::Revisions], true) || blank($article->content_body)) {
            throw ValidationException::withMessages(['stage' => 'The AI check runs on its own when a piece is submitted. You can run it again while you edit the piece.']);
        }
        ScoreArticle::dispatch($article->workspace_id, $article->id, $article->revision, again: true);
    }

    /** The Team Leader's score. It is the one that counts. */
    public function score(User $user, Article $article, array $categories, ?string $notes): ArticleScore
    {
        return DB::transaction(function () use ($user, $article, $categories, $notes) {
            $article = $this->lock($article);
            abort_unless($user->can('score', $article), 403);
            if ($problem = $this->leaders->problem($article->client)) {
                throw ValidationException::withMessages(['score' => "$problem An Admin has to choose one first."]);
            }
            abort_unless($this->leads($user, $article->client), 403, 'Only the Team Leader responsible for this client gives the score that counts.');
            if (! in_array($article->stage, [Stage::TlEdit, Stage::ClientReview, Stage::Approved, Stage::Delivered, Stage::Published], true)) {
                throw ValidationException::withMessages(['score' => 'Score a piece once it has been submitted and checked.']);
            }

            return $this->storeScore($article, $user, 'human', $categories, $notes);
        });
    }

    /**
     * Saves the editor. The caller sends the revision it started from; if
     * someone saved in between, nothing is overwritten.
     */
    public function saveDraft(User $user, Article $article, string $title, string $body, int $baseRevision, bool $together = false): Article
    {
        return DB::transaction(function () use ($user, $article, $title, $body, $baseRevision, $together) {
            $article = $this->lock($article);
            abort_unless($user->can('update', $article), 403);
            abort_if($article->revision !== $baseRevision, 409, 'Someone else saved this piece while you were editing. Copy your changes, then reload.');
            if ($article->content_body === $body && $article->title === $title) {
                return $article;
            }
            $last = $article->versions()->latest('revision')->first();
            // Keep the text as it was before this editing session, not every few seconds of typing.
            // People who edit together take turns saving, so there only the time counts.
            if (filled($article->content_body) && (! $last || (! $together && $last->user_id !== $user->id) || $last->created_at->lt(now()->subMinutes(10)))) {
                $this->snapshot($article, $user, 'autosave');
            }
            $article->fill(['title' => $title, 'content_body' => $body, 'word_count' => self::words($body)])->save();
            if ($article->stage === Stage::BriefReady) {
                $this->move($article, Stage::Writing, $user);
            }

            return $article;
        });
    }

    /** The text was changed elsewhere while people were typing. That change stays; what they typed goes into the history. */
    public function keepUnsaved(User $user, Article $article, string $title, string $body): Article
    {
        return DB::transaction(function () use ($user, $article, $title, $body) {
            $article = $this->lock($article);
            [$currentTitle, $currentBody] = [$article->title, (string) $article->content_body];
            if ($currentTitle === $title && $currentBody === $body) {
                return $article;
            }
            $article = $this->saveDraft($user, $article, $title, $body, $article->revision, together: true);
            $this->snapshot($article, $user, 'unsaved');

            return $this->saveDraft($user, $article, $currentTitle, $currentBody, $article->revision, together: true);
        });
    }

    public function restore(User $user, Article $article, int $versionId): Article
    {
        $version = $article->versions()->findOrFail($versionId);

        return DB::transaction(function () use ($user, $article, $version) {
            $article = $this->lock($article);
            abort_unless($user->can('update', $article), 403);
            // The text being replaced is always kept, however recent the last copy is.
            if (filled($article->content_body)) {
                $this->snapshot($article, $user, 'replaced');
            }

            return $this->saveDraft($user, $article, $version->title, (string) $version->body, $article->revision);
        });
    }

    public static function words(?string $body): int
    {
        // Heading and list marks are not words.
        return count(preg_split('/\s+/u', preg_replace('/^\s*(?:#{1,3}|-|\d+\.)\s+/mu', '', strip_tags((string) $body)), -1, PREG_SPLIT_NO_EMPTY));
    }

    private function mayTake(User $user, Article $article, string $action): bool
    {
        $workspace = $article->workspace_id;
        $role = $user->roleInWorkspace($workspace);
        if (in_array($action, ['client_approve', 'client_changes'], true) && $role === UserRole::Client) {
            return $user->hasPermission('portal.content.approve', $workspace) && $user->grantedClients($workspace)->whereKey($article->client_id)->exists();
        }
        $owns = $article->assigned_writer_id === $user->id && $this->reaches($user, $article->client);

        return match ($action) {
            'start_writing' => $this->manages($user, $article) || ($owns && $user->hasPermission('delivery.articles.edit', $workspace)),
            'submit' => ($owns || $this->manages($user, $article)) && $user->hasPermission('delivery.articles.submit', $workspace),
            'publish' => ($this->manages($user, $article) || $this->reaches($user, $article->client)) && $user->hasPermission('delivery.uploads.record', $workspace),
            'request_revisions', 'reopen' => $this->manages($user, $article) && $user->hasPermission('delivery.articles.review', $workspace),
            'send_to_client', 'release', 'client_approve', 'client_changes' => $this->leads($user, $article->client) && $this->manages($user, $article) && $user->hasPermission('delivery.articles.approve', $workspace),
            default => $this->manages($user, $article),
        };
    }

    /** Always before the piece or its entry, in the same order as a release of the plan. */
    private function lockClient(Client $client): void
    {
        Client::query()->lockForUpdate()->find($client->id);
    }

    private function leads(User $user, Client $client): bool
    {
        return $client->team_leader_id === $user->id && $this->leaders->problem($client) === null;
    }

    /** Someone who runs the work, but may not speak to this client, is told who can. */
    public function leaderNote(User $user, Article $article): ?string
    {
        if (! in_array($article->stage, [Stage::TlEdit, Stage::ClientReview], true) || ! $this->manages($user, $article) || $this->leads($user, $article->client)) {
            return null;
        }

        return ($problem = $this->leaders->problem($article->client))
            ? "$problem This piece is on hold until an Admin chooses one."
            : 'Only the client\'s Team Leader can score this piece, send it to the client or record their answer.';
    }

    private function explainMissingLeader(User $user, Article $article, string $action): void
    {
        if (in_array($action, self::LEADER_ONLY, true) && $user->roleInWorkspace($article->workspace_id) !== UserRole::Client
            && $this->manages($user, $article) && ($problem = $this->leaders->problem($article->client))) {
            throw ValidationException::withMessages(['team_leader' => "$problem An Admin has to choose one before work goes to the client."]);
        }
    }

    private function manages(User $user, Article $article): bool
    {
        return $user->hasPermission('delivery.workflow.manage', $article->workspace_id) && $this->reaches($user, $article->client);
    }

    private function reaches(User $user, Client $client): bool
    {
        return $user->isSuperAdmin() || $user->canAccessClient($client->id, $client->workspace_id);
    }

    public function allowMethod(Article $article, string $method): void
    {
        if (! in_array($method, ContentTypeService::deliveryMethods($article), true)) {
            throw ValidationException::withMessages(['method' => 'This type is not delivered that way.']);
        }
    }

    private function ensureReady(Article $article, string $action, array $data): void
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        $rules = ContentTypeService::rulesOf($article);
        $releases = in_array($action, ['send_to_client', 'release'], true);
        $brief = $action === 'brief_ready' ? ContentTypeService::writtenBrief($article) : [];
        $absent = $action === 'brief_ready' ? array_filter($rules['required_brief'], fn (string $field) => in_array($field, ContentTypeService::BRIEF_FACTS, true) ? blank($article->$field) : ! isset($brief[$field])) : [];
        $lacking = $releases || $action === 'publish' ? array_filter(ContentTypeService::PUBLISH_NEEDS, fn (string $field) => in_array($field, $rules['publish_needs'], true) && blank($article->$field), ARRAY_FILTER_USE_KEY) : [];
        $open = $releases ? array_diff($rules['checklist'], self::ticked($article)) : [];
        match (true) {
            $action === 'brief_ready' && ! isset($brief['summary']) && ! isset($brief['outline']) => $fail('brief', 'Write the brief first.'),
            $absent !== [] => $fail('brief', 'This type also needs in the brief: '.implode(', ', array_map(fn (string $field) => self::BRIEF_LABELS[$field] ?? $field, $absent)).'.'),
            $action === 'start_writing' && ! $article->assigned_writer_id => $fail('writer', 'Assign a writer first.'),
            $action === 'submit' && (blank($article->content_body) || trim((string) $article->content_body) === trim((string) $rules['article_template'])) => $fail('content_body', 'There is nothing to submit yet.'),
            $action === 'release' && $rules['client_review'] => $fail('stage', 'The client has to review this piece. Send it to the client.'),
            $releases && ! $article->scores()->where('score_type', 'human')->where('scored_by_user_id', $article->client->team_leader_id)->where('article_revision', $article->revision)->exists() => $fail('score', 'Score this version before sending it to the client.'),
            $open !== [] => $fail('checklist', 'Tick the review checklist for this version first: '.implode('; ', $open).'.'),
            $lacking !== [] => $fail('publish', 'This type needs '.implode(', ', $lacking).' before it can go live.'.($action === 'publish' ? ' Reopen the piece to add it.' : '')),
            $action === 'publish' && ! filter_var($data['published_url'] ?? '', FILTER_VALIDATE_URL) => $fail('published_url', 'Enter the live URL.'),
            $action === 'publish' && ! $article->client_approved_at => $fail('stage', 'The client has not approved this piece.'),
            default => null,
        };
    }

    private function move(Article $article, Stage $to, ?User $user, ?string $note = null): void
    {
        $from = $article->stage;
        $article->stage = $to;
        $article->status = $to->articleStatus();
        $article->save();
        $article->transitions()->create(['workspace_id' => $article->workspace_id, 'user_id' => $user?->id, 'from_stage' => $from, 'to_stage' => $to, 'note' => $note]);
        ContentCalendarEntry::query()->where('article_id', $article->id)->update(['status' => match ($to) {
            Stage::NotStarted => ContentCalendarStatus::Planned,
            Stage::BriefReady => ContentCalendarStatus::Assigned,
            Stage::Writing, Stage::Revisions => ContentCalendarStatus::Writing,
            Stage::Submitted, Stage::AiCheck, Stage::TlEdit, Stage::ClientReview => ContentCalendarStatus::Review,
            Stage::Approved, Stage::Delivered => ContentCalendarStatus::Approved,
            Stage::Published => ContentCalendarStatus::Published,
        }]);
        $this->activity->log(ActivityEvent::ArticleStageChanged, $article->client->workspace, $user, $article, ['title' => $article->title, 'from' => $from?->value, 'to' => $to->value]);
    }

    private function afterMove(User $actor, Article $article, string $action, ?string $note): void
    {
        $title = "\"{$article->title}\"";
        $path = $this->path($article);
        $key = "$article->id:$article->revision:$action:".$article->transitions()->count();
        $leader = $article->client->team_leader_id;
        $writer = $article->assigned_writer_id;
        $clients = fn () => $this->notifier->members($article->workspace_id, UserRole::Client, $article->client);
        $send = fn (iterable $to, string $event, string $text, ?string $link = null) => $this->notifier->send($article->workspace_id, $to, $event, $text, $link ?? $path, $key);

        match ($action) {
            'brief_ready' => $send([$writer], 'piece.brief_ready', "The brief of $title is ready."),
            'start_writing' => $send(array_diff([$leader], [$actor->id]), 'piece.writing', "Writing started on $title."),
            'submit' => $send([$writer], 'piece.submitted_writer', "$title was submitted. The quality check is running."),
            'request_revisions', 'reopen' => $send([$writer], 'piece.revisions', "$title needs changes: $note"),
            'send_to_client' => $this->tellClient($actor, $article),
            'client_changes' => $send([$leader, $writer], 'piece.client_changes', "The client asked for changes on $title: $note"),
            'client_approve' => ContentTypeService::rulesOf($article)['va_upload'] ? $send([$leader, ...$this->notifier->members($article->workspace_id, UserRole::Va, $article->client)], 'piece.client_approved', "The client approved $title. It is ready to upload.", 'uploads') : $send([$leader], 'piece.client_approved', "The client approved $title."),
            'release' => $send([$writer, ...ContentTypeService::rulesOf($article)['va_upload'] ? $this->notifier->members($article->workspace_id, UserRole::Va, $article->client) : []], 'piece.released', "$title was released by the Team Leader.", ContentTypeService::rulesOf($article)['va_upload'] ? 'uploads' : null),
            'publish' => [$send([$leader], 'piece.live', "$title is live."), $send($clients(), 'piece.live', "$title is live.", 'dashboard'), $this->tellClientLive($actor, $article)],
            default => null,
        };
    }

    /** The email with the live address waits for the Team Leader like any other. */
    private function tellClientLive(User $actor, Article $article): void
    {
        // A VA publishes and may not read contacts or the outbox; the email is only prepared here.
        DatabaseContext::forWorkspace($article->workspace_id, fn () => $this->draftLiveEmail($actor, $article));
    }

    private function draftLiveEmail(User $actor, Article $article): void
    {
        if ($contact = $article->client->contacts()->whereNotNull('email')->orderBy('id')->first()) {
            $this->outbox->draft($article->client, $actor, [
                'to' => $contact->email, 'subject' => "$article->title is live",
                'body' => "Hi {$contact->name},\n\n\"{$article->title}\" is live:\n{$article->published_url}\n\nWe follow its rankings, clicks and enquiries from today. You can see them in the portal.\n\nThank you",
                'source' => 'delivery', 'source_key' => "live:$article->id:".$article->transitions()->count(), 'article_id' => $article->id,
            ]);
        } else {
            $this->warnNoContact($article, 'is live');
        }
    }

    /** Without an address there is no email. The Team Leader hears it instead of assuming the client was told. */
    private function warnNoContact(Article $article, string $what): void
    {
        $this->notifier->send($article->workspace_id, array_filter([$article->client->team_leader_id]), 'piece.no_contact',
            "\"{$article->title}\" $what, but {$article->client->name} has no contact with an email address. No email was written.", "editor/$article->id", "$article->id:$what:$article->revision");
    }

    /** The client sees the piece in the portal; the email about it waits for the Team Leader like any other. */
    private function tellClient(User $actor, Article $article): void
    {
        $contact = $article->client->contacts()->whereNotNull('email')->orderBy('id')->first();
        if ($contact) {
            $this->outbox->draft($article->client, $actor, [
                'to' => $contact->email, 'subject' => $article->title.': ready for your review',
                'body' => "Hi {$contact->name},\n\n\"{$article->title}\" is ready for you to review in the portal. You can approve it there or ask for changes:\n".PortalLink::to($article->client, 'content-plan', ['piece' => $article->id])."\n\nThank you",
                'source' => 'delivery', 'source_key' => "review:$article->id:$article->revision", 'article_id' => $article->id,
            ]);
        } else {
            $this->warnNoContact($article, 'is ready for review');
        }
        $this->notifier->send($article->workspace_id, $this->notifier->members($article->workspace_id, UserRole::Client, $article->client),
            'piece.client_review', "\"{$article->title}\" is ready for your review.", 'content-plan', "$article->id:$article->revision");
    }

    private function storeScore(Article $article, ?User $user, string $type, array $categories, ?string $notes, ?array $details = null, ?int $promptVersion = null): ArticleScore
    {
        $scores = [];
        foreach (DeliveryScoreCategory::cases() as $category) {
            $scores[$category->value] = max(0, min(DeliveryScoreCategory::MAX, (int) ($categories[$category->value] ?? 0)));
        }
        $total = array_sum($scores);
        $this->activity->log(ActivityEvent::ArticleScored, $article->client->workspace, $user, $article, ['title' => $article->title, 'score_type' => $type, 'overall_score' => $total]);

        return $article->scores()->create([
            'workspace_id' => $article->workspace_id, 'scored_by_user_id' => $user?->id, 'score_type' => $type, 'overall_score' => $total,
            'category_scores' => $scores, 'tier' => DeliveryScoreCategory::tier($total), 'feedback' => $notes ? trim($notes) : null, 'details' => $details, 'prompt_version_id' => $promptVersion, 'article_revision' => $article->revision,
        ]);
    }

    private function snapshot(Article $article, User $user, string $reason): void
    {
        $article->versions()->firstOrCreate(['revision' => $article->revision], [
            'workspace_id' => $article->workspace_id, 'user_id' => $user->id, 'reason' => $reason,
            'title' => $article->title, 'body' => $article->content_body, 'word_count' => (int) $article->word_count,
        ]);
    }

    private function lock(Article $article): Article
    {
        return Article::query()->with('client.workspace')->lockForUpdate()->findOrFail($article->id);
    }

    private function path(Article $article): string
    {
        return "editor/$article->id";
    }
}
