<?php

namespace App\Http\Controllers\Pages;

use App\Enums\TaskStatus;
use App\Http\Resources\ArticleResource;
use App\Http\Resources\ClientResource;
use App\Http\Resources\UserResource;
use App\Models\Article;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientService;
use App\Services\Content\ArticleService;
use App\Services\Content\ArticleWorkflow;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkspacePageController extends PortalPageController
{
    /** Modules that are routed but belong to a later delivery phase. */
    private const PLANNED_PAGES = ['content', 'seo', 'outreach', 'reports'];

    public function __construct(private TenantContext $tenant, private ClientService $clients, private ArticleService $articles) {}

    private function directory(Request $request, ?string $slug = null): View
    {
        return $this->page('client-directory', [
            'clients' => $this->clients->directory($this->tenant->workspace(), $request->user(), slug: $slug),
        ]);
    }

    public function dashboard(Request $request): View
    {
        if ($request->attributes->get('client_directory')) {
            return $this->directory($request);
        }
        if ($request->attributes->get('workspace_landing')) {
            return $this->page('workspace-landing');
        }
        $workspace = $this->tenant->workspace();
        $user = $request->user();

        return $this->page('dashboard', [
            'stats' => [
                'clients' => Client::query()->whereBelongsTo($workspace)->visibleTo($user, $workspace)->count(),
                'open_tasks' => Task::query()->whereBelongsTo($workspace)->visibleTo($user, $workspace)->where('status', '!=', TaskStatus::Completed)->count(),
                'my_open_tasks' => Task::query()->whereBelongsTo($workspace)->visibleTo($user, $workspace)->where('assigned_to', $user->id)->where('status', '!=', TaskStatus::Completed)->count(),
                'documents' => ClientDocument::query()->whereBelongsTo($workspace)->visibleTo($user, $workspace)->count(),
            ],
        ]);
    }

    public function clients(Request $request): View
    {
        if (! $request->attributes->get('client_directory')) {
            $this->authorize('viewAny', [Client::class, $this->tenant->workspace()]);
        }

        return $request->attributes->get('client_directory') ? $this->directory($request) : $this->page('clients');
    }

    public function createClient(): View
    {
        $this->authorize('create', [Client::class, $this->tenant->workspace()]);

        return $this->page('client-create');
    }

    public function showClient(Request $request, string $workspace, string $client): View
    {
        if ($request->attributes->get('client_directory')) {
            return $this->directory($request, $client);
        }
        $client = $this->clients->findBySlug($this->tenant->workspace(), $client);
        $this->authorize('view', $client);

        $client->loadCount([
            'documents',
            'tasks',
            'tasks as open_tasks_count' => fn ($query) => $query->where('status', '!=', TaskStatus::Completed),
        ]);

        return $this->page('client-detail', [
            'client' => (new ClientResource($client))->resolve($request),
            'team' => $client->members()->wherePivot('workspace_id', $client->workspace_id)->activeIn($this->tenant->workspace())->orderBy('name')->get(['users.id', 'name'])
                ->map(fn (User $member) => ['id' => $member->id, 'name' => $member->name, 'role' => $member->membershipFor($client->workspace_id)->role->label()]),
            'form_options' => $this->taskFormOptions($request->user()),
            'writers' => $this->writerOptions($client),
            'can' => ['create_article' => $request->user()->can('create', [Article::class, $client])],
        ]);
    }

    public function createArticle(Request $request, string $workspace, string $client): View
    {
        $client = $this->clients->findBySlug($this->tenant->workspace(), $client);
        $this->authorize('create', [Article::class, $client]);

        // Starting from a calendar entry prefills the form and links the result to it.
        $entry = $request->user()->hasPermission('delivery.calendar.update', $client->workspace_id) && $request->filled('calendar_entry')
            ? $client->calendarEntries()->whereNull('article_id')->find($request->integer('calendar_entry'))
            : null;

        return $this->page('article-create', [
            ...$this->articlePageData($request, $client),
            'calendar_entry' => $entry?->only(['id', 'title', 'target_keyword', 'secondary_keywords', 'search_intent', 'content_pillar_id', 'assigned_writer_id']),
        ]);
    }

    public function showArticle(Request $request, string $workspace, string $client, int $article): View
    {
        return $this->articlePage($request, 'article-show', 'view', $client, $article);
    }

    public function editArticle(Request $request, string $workspace, string $client, int $article): View
    {
        return $this->articlePage($request, 'article-edit', 'update', $client, $article);
    }

    public function editClient(Request $request, string $workspace, string $client): View
    {
        $client = $this->clients->findBySlug($this->tenant->workspace(), $client);
        $this->authorize('update', $client);

        return $this->page('client-edit', ['client' => (new ClientResource($client))->resolve($request)]);
    }

    public function tasks(Request $request): View
    {
        abort_unless($request->user()->hasPermission('operations.tasks.view', $this->tenant->workspace()), 403);

        return $this->page('tasks', ['form_options' => $this->taskFormOptions($request->user())]);
    }

    public function documents(Request $request): View
    {
        abort_unless($request->user()->hasPermission('operations.documents.view', $this->tenant->workspace()), 403);

        return $this->page('documents', ['form_options' => $this->taskFormOptions($request->user())]);
    }

    public function activity(): View
    {
        $this->authorize('viewActivity', $this->tenant->workspace());

        return $this->page('activity');
    }

    public function team(): View
    {
        $this->authorize('viewAny', [User::class, $this->tenant->workspace()]);

        return $this->page('team');
    }

    public function createMember(): View
    {
        $workspace = $this->tenant->workspace();
        $this->authorize('create', [User::class, $workspace]);

        return $this->page('team-create', ['form_clients' => $this->clientOptions($workspace)]);
    }

    public function showMember(Request $request, string $workspace, User $user): View
    {
        return $this->memberPage($request, 'team-show', 'view', $user);
    }

    public function editMember(Request $request, string $workspace, User $user): View
    {
        return $this->memberPage($request, 'team-edit', 'update', $user);
    }

    public function settings(): View
    {
        abort_unless(request()->user()->hasPermission('workspace.settings.view', $this->tenant->workspace()), 403);

        return $this->page('settings');
    }

    public function profile(): View
    {
        return $this->page('profile');
    }

    public function planned(string $workspace, string $module): View
    {
        abort_unless(in_array($module, self::PLANNED_PAGES, true), 404);

        return $this->page($module);
    }

    private function memberPage(Request $request, string $page, string $ability, User $member): View
    {
        $workspace = $this->tenant->workspace();

        abort_unless($member->membershipFor($workspace), 404);
        $this->authorize($ability, $member);

        return $this->page($page, [
            'selected_user' => (new UserResource($member))->resolve($request),
            'form_clients' => $this->clientOptions($workspace),
        ]);
    }

    private function articlePage(Request $request, string $page, string $ability, string $clientSlug, int $id): View
    {
        $client = $this->clients->findBySlug($this->tenant->workspace(), $clientSlug);
        $article = $this->articles->findForClient($client, $id);
        $this->authorize($ability, $article);

        return $this->page($page, [
            ...$this->articlePageData($request, $client),
            'article' => (new ArticleResource($article))->resolve($request),
        ]);
    }

    private function articlePageData(Request $request, Client $client): array
    {
        return [
            'client' => $client->only(['id', 'name', 'slug']),
            'writers' => $this->writerOptions($client),
            'article_status_choices' => ArticleWorkflow::statuses($request->user(), $client->workspace_id, null),
            'pillars' => ! $request->user()->hasPermission('delivery.pillars.view', $client->workspace_id) ? [] : $client->contentPillars()->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'active'])
                ->map(fn ($pillar) => ['value' => $pillar->id, 'label' => $pillar->name, 'active' => $pillar->active]),
        ];
    }

    private function writerOptions(Client $client): array
    {
        return User::query()->assignableToClient($client)->orderBy('name')->get(['users.id', 'name'])
            ->map(fn (User $user) => ['value' => $user->id, 'label' => $user->name])
            ->all();
    }

    private function page(string $page, array $pageData = []): View
    {
        return $this->render($page, 'workspace', $pageData, $this->tenant->workspace());
    }

    /**
     * Select options for task and document forms, limited to what the user may use.
     */
    private function taskFormOptions(User $user): array
    {
        $workspace = $this->tenant->workspace();

        return [
            'clients' => Client::query()->whereBelongsTo($workspace)->visibleTo($user, $workspace)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Client $client) => ['value' => $client->id, 'label' => $client->name]),
            'assignees' => User::query()->activeIn($this->tenant->workspace())
                ->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $member) => ['value' => $member->id, 'label' => $member->name]),
        ];
    }

    private function clientOptions(Workspace $workspace): array
    {
        return Client::query()->whereBelongsTo($workspace)->orderBy('name')->get(['id', 'workspace_id', 'name', 'slug'])
            ->map(fn (Client $client) => $client->only(['id', 'workspace_id', 'name', 'slug']))
            ->all();
    }
}
