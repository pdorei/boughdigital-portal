<?php

namespace App\Http\Controllers\Pages;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Http\Resources\ArticleResource;
use App\Http\Resources\ClientResource;
use App\Http\Resources\UserResource;
use App\Models\Article;
use App\Models\Client;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientService;
use App\Services\Content\ArticleService;
use App\Services\Content\ArticleWorkflow;
use App\Services\Delivery\EditorService;
use App\Services\Users\StaffDetailsService;
use App\Services\Workspaces\WaitingWorkService;
use App\Support\Routing\WorkspaceFeatures;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkspacePageController extends PortalPageController
{
    /** Old address => the pages that took its place. The first one this person may open is used. */
    private const MOVED = ['content' => ['calendar', 'pieces'], 'seo' => ['performance'], 'outreach' => ['sales'], 'reports' => ['performance', 'client-reports']];

    public function __construct(private TenantContext $tenant, private ClientService $clients, private ArticleService $articles) {}

    private function directory(Request $request, ?string $slug = null): View
    {
        return $this->page('client-directory', [
            'clients' => $this->clients->directory($this->tenant->workspace(), $request->user(), slug: $slug),
        ]);
    }

    public function dashboard(Request $request, WaitingWorkService $waiting): View
    {
        if ($request->attributes->get('client_directory')) {
            return $request->user()->hasPermission('portal.overview.view', $this->tenant->workspace()) ? $this->page('client-home') : $this->directory($request);
        }
        if ($request->attributes->get('workspace_landing')) {
            return $this->page('workspace-landing');
        }
        $workspace = $this->tenant->workspace();
        $user = $request->user();
        if ($user->roleInWorkspace($workspace) === UserRole::Sales) {
            return $this->page('sales');
        }
        // Writers and VAs start where their work is.
        foreach ([[UserRole::Writer, 'my-work'], [UserRole::Va, 'uploads']] as [$role, $home]) {
            if ($user->roleInWorkspace($workspace) === $role && WorkspaceFeatures::canOpen($user, $workspace, $home)) {
                return $this->page($home);
            }
        }

        return $this->page('dashboard', $waiting->dashboard($workspace, $user));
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

        $client->load(['teamLeader:id,name', 'leadWriter:id,name', 'salesType:id,name'])->loadCount([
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

        return $this->page('team-create', ['form_clients' => $this->clientOptions($workspace), 'form_team_leaders' => StaffDetailsService::leaders($workspace)]);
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

    /** Portal 2027 pages. The data is loaded, and authorized again, through the API. */
    public function feature(Request $request, string $workspace, string $page): View
    {
        abort_unless(WorkspaceFeatures::canOpen($request->user(), $this->tenant->workspace(), $page), 403);

        return $this->page($page);
    }

    public function editor(Request $request, string $workspace, int $article, EditorService $editor): View
    {
        return $this->page('editor', ['article_id' => $editor->find($this->tenant->workspace(), $request->user(), $article)->id]);
    }

    public function moved(Request $request, string $workspace, string $module): RedirectResponse
    {
        $page = array_find(self::MOVED[$module] ?? [], fn (string $page) => WorkspaceFeatures::canOpen($request->user(), $this->tenant->workspace(), $page)) ?? abort(403);

        return redirect("/$workspace/$page");
    }

    private function memberPage(Request $request, string $page, string $ability, User $member): View
    {
        $workspace = $this->tenant->workspace();

        abort_unless($member->membershipFor($workspace), 404);
        $this->authorize($ability, $member);

        return $this->page($page, [
            'selected_user' => (new UserResource($member))->resolve($request),
            'form_clients' => $this->clientOptions($workspace),
            'form_team_leaders' => StaffDetailsService::leaders($workspace),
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
        if (! array_any(['delivery.articles.assign', 'delivery.articles.create', 'delivery.calendar.create'], fn (string $permission) => request()->user()->hasPermission($permission, $client->workspace_id))) {
            return [];
        }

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
            // Only who hands out tasks needs the names of everyone.
            'assignees' => ! array_any(['operations.tasks.create', 'operations.tasks.update'], fn (string $permission) => $user->hasPermission($permission, $workspace)) ? [] : User::query()->activeIn($this->tenant->workspace())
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
