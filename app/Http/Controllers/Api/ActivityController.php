<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityResource;
use App\Models\ActivityLog;
use App\Services\Authorization\WorkspacePermissions;
use App\Services\Clients\ClientService;
use App\Support\Pagination;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ActivityController extends Controller
{
    public function __construct(private ClientService $clients, private TenantContext $tenant) {}

    /**
     * Workspace-wide history is for workspace admins; a client's history is
     * visible to anyone who can view that client.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $workspace = $this->tenant->workspace();
        $client = $request->filled('client_id')
            ? $this->clients->findInWorkspace($workspace, $request->integer('client_id'))
            : null;

        $client ? $this->authorize('view', $client) : $this->authorize('viewActivity', $workspace);

        if ($client) {
            abort_unless($request->user()->hasPermission('operations.client_activity.view', $workspace), 403);
        }
        $query = ActivityLog::query()
            ->with(['user:id,name', 'client:id,name,slug'])
            ->whereBelongsTo($workspace)
            ->when($client, fn ($query) => $query->whereBelongsTo($client))
            ->latest('created_at')
            ->latest('id');

        $abilities = WorkspacePermissions::abilities($request->user(), $workspace);
        if (! ($abilities['workspace.clients.view'] ?? false)) {
            $query->whereNull('client_id');
        }
        foreach ([
            'client.' => 'workspace.clients', 'client.ai_config_' => 'operations.ai_config',
            'task.' => 'operations.tasks', 'document.' => 'operations.documents',
            'integration.' => 'operations.integrations', 'competitor.' => 'operations.competitors',
            'content_pillar.' => 'delivery.pillars', 'content_calendar.' => 'delivery.calendar',
            'article.' => 'delivery.articles', 'article.scored' => 'delivery.scores',
        ] as $prefix => $permission) {
            if (! ($abilities[$permission.'.view'] ?? false)) {
                $query->where('action', 'not like', $prefix.'%');
            }
        }

        return ActivityResource::collection(Pagination::paginate($query, $request->only(['page', 'per_page'])));
    }
}
