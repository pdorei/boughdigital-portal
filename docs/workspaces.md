# Workspaces

Workspace URLs use `/{workspace}/...`, where `{workspace}` is `workspaces.slug`. The slug is a routing label only, never an authorization boundary or a storage key.

Middleware order for workspace routes:

1. `auth` (portal pages and the portal API) or `auth:sanctum` (MCP)
2. `workspace.resolve`
3. `workspace.access`

`ResolveWorkspace` loads an active workspace by slug into `TenantContext` and the request attributes. `EnsureWorkspaceAccess` rejects inactive users and users who do not belong to the workspace. Record IDs from the URL are always looked up inside the resolved workspace (`findInWorkspace`), so an ID from another workspace returns 404.

## Membership

A global account can belong to many workspaces. An active account, active workspace and active `workspace_user` row are required for regular access. A Super Admin has platform access without membership. The last dashboard preference only affects redirects. Successful page visits update it, API calls and queued jobs do not. A full dashboard navigation refreshes branding, abilities, date preferences and data. A disabled membership stays available to administrators for reactivation.

"Remove from workspace" deletes the selected membership and revokes that workspace's grants and tokens. The account, its other memberships and every owned record stay intact. "Delete user" (Super Admin only) deletes the account; ownership columns on tasks and documents become null. A workspace does not need an Admin.

## Lifecycle

Workspaces are activated/deactivated rather than deleted. Permanent deletion is only allowed for an inactive workspace with no clients, tasks or documents; members are detached and activity history is kept.

## Storage layout

Files are keyed by immutable IDs:

```
workspaces/{workspace_id}/logo/logo-<random>.<ext>                (public disk or S3)
workspaces/{workspace_id}/clients/{client_id}/documents/<uuid>.<ext>  (private disk or S3)
```

`workspaces.logo_disk` and `documents.storage_disk` record where each file lives, so switching the platform driver does not break existing files. Private documents are only served through `GET /{workspace}/api/documents/{id}/download`, which authorizes the request and streams the file (local) or redirects to a 5-minute signed URL (S3). `php artisan workspaces:migrate-storage` moves files from the old slug-based layout.

## Settings

`workspaces.settings` (JSONB) holds `timezone`, `date_format` and `datetime_format`. The sales schedule (`sales`) and `satisfaction_weights` are stored there too and are changed on their own pages. Updates only touch known keys, so unknown keys survive. Workspace admins may change these settings; name, slug and branding are Super Admin only.

## Restricted memberships

The switcher, chooser and login redirects include every active membership in an active workspace. Role, permissions, client grants and the presence of an Admin do not matter. Client memberships open the client portal and Sales memberships open the sales page. Without the permission for it, both open a landing page without business data. An account may have internal access in another tab. The URL determines which policy and response apply on every request.

## Optional Admin and client access

Super Admins manage every workspace, so a workspace can be active without an Admin or without members. `initial_admin_id` optionally assigns an existing active non-platform account at creation. An Admin reaches every client in the workspace automatically. Other roles need client grants. Role grants are global. See [permission behavior](global-permissions.md).
