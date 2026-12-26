<?php

namespace App\Http\Controllers\Admin\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Services\Authorization\RolePermissionService;
use Illuminate\Http\Request;

class RolePermissionController extends Controller
{
    public function __construct(private RolePermissionService $permissions) {}

    public function show(Request $request, UserRole $role): array
    {
        return $this->permissions->read($request->user(), $role);
    }

    public function update(Request $request, UserRole $role): array
    {
        $input = $request->validate(['revision' => 'required|string', 'permissions' => 'present|array|list', 'permissions.*' => 'string|distinct']);

        return $this->permissions->save($request->user(), $role, $input['revision'], $input['permissions']);
    }

    public function reset(Request $request, UserRole $role): array
    {
        $input = $request->validate(['revision' => 'required|string']);

        return $this->permissions->save($request->user(), $role, $input['revision'], null);
    }
}
