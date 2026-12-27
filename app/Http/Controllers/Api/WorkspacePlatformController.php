<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Prompt;
use App\Services\Ai\AiService;
use App\Services\Authorization\PermissionRegistry;
use App\Services\Integrations\IntegrationStatusService;
use App\Services\Platform\PortalDefaults;
use App\Services\Platform\PortalSender;
use App\Services\Workspaces\WaitingWorkService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Platform settings as a workspace Admin may read them. Changing them stays with Super Admins under /admin. */
class WorkspacePlatformController extends Controller
{
    public function __construct(private TenantContext $tenant) {}

    /** The numbers next to the menu. */
    public function badges(Request $request, WaitingWorkService $waiting): JsonResponse
    {
        return response()->json(['data' => (object) $waiting->badges($this->tenant->workspace(), $request->user())]);
    }

    public function services(IntegrationStatusService $services): JsonResponse
    {
        $this->authorize('updateSettings', $this->tenant->workspace());

        return response()->json(['data' => $services->all()]);
    }

    public function defaults(): JsonResponse
    {
        $this->authorize('updateSettings', $this->tenant->workspace());

        return response()->json(['data' => PortalDefaults::all(), 'sender' => ['name' => PortalSender::name(), 'address' => PortalSender::address()]]);
    }

    /** What each role may do today: the grants a Super Admin saved, within the limits of the role. */
    public function roles(): JsonResponse
    {
        $this->authorize('updateSettings', $this->tenant->workspace());
        $granted = DB::table('role_permissions')->get(['role', 'permission'])->groupBy('role')->map(fn ($rows) => $rows->pluck('permission')->flip());

        return response()->json(['data' => array_map(function (UserRole $role) use ($granted) {
            $items = array_intersect_key(PermissionRegistry::all(), array_flip(PermissionRegistry::keys($role)));
            $on = array_filter($items, fn (array $item) => ! $item['configurable'] || isset($granted[$role->value][$item['key']]));

            return ['role' => $role->value, 'label' => $role->label(), 'groups' => collect($on)->groupBy('module')->map(fn ($rows, $module) => ['module' => $module, 'items' => $rows->pluck('label')->values()])->values(), 'off' => collect($items)->diffKeys($on)->pluck('label')->values()];
        }, UserRole::workspaceRoles())]);
    }

    public function prompts(AiService $ai): JsonResponse
    {
        $this->authorize('updateSettings', $this->tenant->workspace());

        return response()->json(['data' => array_map(fn (Prompt $prompt) => [
            'key' => $prompt->key, 'name' => $prompt->name, 'description' => $prompt->description, 'version' => $prompt->currentVersion->version, 'system' => $prompt->currentVersion->system, 'template' => $prompt->currentVersion->template,
            'model' => $ai->modelLabel($prompt->currentVersion, $prompt->key), 'verified' => $prompt->currentVersion->verified_at !== null,
        ], $ai->catalogue())]);
    }
}
