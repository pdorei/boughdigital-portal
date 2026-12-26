<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Users\StoreUserRequest;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Users\UserService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UserController extends Controller
{
    public function __construct(private UserService $users, private TenantContext $tenant) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $workspace = $this->tenant->workspace();
        $this->authorize('viewAny', [User::class, $workspace]);

        return UserResource::collection($this->users->list($workspace, $request->user(), $request->only(['search', 'role', 'status', 'page', 'per_page'])));
    }

    public function store(StoreUserRequest $request): UserResource
    {
        return new UserResource($this->users->create($this->tenant->workspace(), $request->user(), $request->validated()));
    }

    public function show(string $workspace, User $user): UserResource
    {
        $this->ensureMember($user);
        $this->authorize('view', $user);

        return new UserResource($user);
    }

    public function update(UpdateUserRequest $request, string $workspace, User $user): UserResource
    {
        $this->ensureMember($user);

        return new UserResource($this->users->updateMember($this->tenant->workspace(), $user, $request->user(), $request->validated()));
    }

    public function activate(Request $request, string $workspace, User $user): UserResource
    {
        $this->ensureMember($user);
        $this->authorize('update', $user);

        return new UserResource($this->users->updateMember($this->tenant->workspace(), $user, $request->user(), ['is_active' => true]));
    }

    public function deactivate(Request $request, string $workspace, User $user): UserResource
    {
        $this->ensureMember($user);
        $this->authorize('deactivate', $user);

        return new UserResource($this->users->updateMember($this->tenant->workspace(), $user, $request->user(), ['is_active' => false]));
    }

    public function removeFromWorkspace(Request $request, string $workspace, User $user): UserResource
    {
        $this->ensureMember($user);
        $this->authorize('removeFromWorkspace', $user);

        return new UserResource($this->users->updateMember($this->tenant->workspace(), $user, $request->user(), null));
    }

    /**
     * {user} is bound globally, so confirm it belongs to the workspace in the URL.
     */
    private function ensureMember(User $user): void
    {
        abort_unless($user->membershipFor($this->tenant->workspace()), 404);
    }
}
