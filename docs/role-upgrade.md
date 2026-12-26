# Workspace role upgrade

This change builds on [multi-workspace membership](membership-upgrade.md). Super Admin remains platform-wide. Each membership has one role. PHP supplies the assignable choices and enforces access through middleware, policies and scoped queries shared by the portal and services.

The incremental PostgreSQL migration permits Sales and Client. Sales has no workspace features. Since 26 December 2026 it can select its workspace and sees an empty landing page. Client can read explicitly granted names and website URLs only. Neither role can use MCP. Existing Employee memberships remain readable but cannot be newly assigned. The two approved development memberships were separately changed to VA with activity records. All seven memberships and the entire client grant table were preserved. Legacy account role fields were left intact.

## Verification

- PASS — Chrome on the isolated testing database verified directory visibility, the API field list, task denial, role options and membership creation and editing.
- PASS — `php artisan test --compact` on PostgreSQL boughdigital_testing, 407 tests and 3,151 assertions.
- PASS — `npm run build` and `vendor/bin/pint --test`.

## Role changes

- `README.md` — Describe the role model
- `AGENTS.md` — Update workspace authorization guidance
- `docs/permissions.md` — Document permissions and legacy roles
- `docs/architecture.md` — Explain workspace role resolution
- `docs/mcp.md` — Document token restrictions
- `docs/workspaces.md` — Explain membership access
- `docs/database.md` — Document role constraints
- `app/Enums/UserRole.php` — Define role lists and assignment options
- `app/Models/User.php` — Resolve active roles and scoped grants
- `app/Models/Task.php` — Restrict task queries to staff
- `app/Models/ClientDocument.php` — Restrict document queries to staff
- `app/Models/Client.php` — Separate directory access from full records
- `app/Policies/ClientPolicy.php` — Authorize directory reads
- `app/Policies/UserPolicy.php` — Protect membership management
- `app/Policies/WorkspacePolicy.php` — Restrict internal workspace access
- `app/Policies/TaskPolicy.php` — Protect historical assignments
- `app/Policies/ClientDocumentPolicy.php` — Restrict document access
- `app/Http/Middleware/EnsureWorkspaceAccess.php` — Allow only approved Client routes
- `app/Http/Requests/Users/StoreUserRequest.php` — Validate assignable roles
- `app/Http/Controllers/Auth/AuthenticatedSessionController.php` — Handle restricted login destinations
- `app/Http/Controllers/Api/ClientController.php` — Serve limited client responses
- `app/Http/Controllers/Pages/WorkspacePageController.php` — Render the directory for restricted members
- `app/View/Composers/PortalComposer.php` — Limit page bootstrap data
- `app/Services/Clients/ClientService.php` — Project granted names and sanitized website URLs
- `app/Services/Users/UserService.php` — Prevent new legacy assignments
- `tests/Feature/DevelopmentUserSeederTest.php` — Verify seed roles
- `tests/Feature/Core/TeamMembershipTest.php` — Check team role changes
- `tests/Feature/Runtime/AdminAndWorkspaceAdminRuntimeFlowTest.php` — Exercise membership administration
- `tests/Feature/Users/SuperAdminRoleTest.php` — Update platform protection scenarios
- `tests/Feature/Users/WorkspaceRoleTest.php` — Test restricted and legacy roles
- `database/migrations/2026_12_24_000200_extend_workspace_roles.php` — Extend the PostgreSQL role constraint
- `database/seeders/DevelopmentUserSeeder.php` — Use supported roles in new examples
- `database/factories/UserFactory.php` — Default new fixtures to Writer
- `resources/js/router/index.jsx` — Route the directory page
- `resources/js/components/forms/Select.jsx` — Support role selection controls
- `resources/js/pages/clients/Directory.jsx` — Render read-only client records
- `resources/js/pages/team/Index.jsx` — Use the workspace role picker
- `resources/js/pages/admin/users/Index.jsx` — Use membership role options
- `resources/js/pages/team/components/MembershipEditor.jsx` — Edit workspace-specific roles
- `resources/js/pages/team/components/WorkspaceRoleSelect.jsx` — Share role choices and restrictions
- `resources/js/pages/team/components/UserForm.jsx` — Require explicit role selection
- `docs/role-upgrade.md` — Record scope and verification

## Suggested commit

First commit the prerequisite membership work separately and start with an empty index. Select only role-related hunks, excluding unrelated edits and any credentials.

```sh
git add -- tests/Feature/Users/WorkspaceRoleTest.php database/migrations/2026_12_24_000200_extend_workspace_roles.php resources/js/pages/clients/Directory.jsx resources/js/pages/team/components/WorkspaceRoleSelect.jsx docs/role-upgrade.md && \
 git add -p -- README.md AGENTS.md docs/permissions.md docs/architecture.md docs/mcp.md docs/workspaces.md docs/database.md app/Enums/UserRole.php app/Models/User.php app/Models/Task.php app/Models/ClientDocument.php app/Models/Client.php app/Policies/ClientPolicy.php app/Policies/UserPolicy.php app/Policies/WorkspacePolicy.php app/Policies/TaskPolicy.php app/Policies/ClientDocumentPolicy.php app/Http/Middleware/EnsureWorkspaceAccess.php app/Http/Requests/Users/StoreUserRequest.php app/Http/Controllers/Auth/AuthenticatedSessionController.php app/Http/Controllers/Api/ClientController.php app/Http/Controllers/Pages/WorkspacePageController.php app/View/Composers/PortalComposer.php app/Services/Clients/ClientService.php app/Services/Users/UserService.php tests/Feature/DevelopmentUserSeederTest.php tests/Feature/Core/TeamMembershipTest.php tests/Feature/Runtime/AdminAndWorkspaceAdminRuntimeFlowTest.php tests/Feature/Users/SuperAdminRoleTest.php database/seeders/DevelopmentUserSeeder.php database/factories/UserFactory.php resources/js/router/index.jsx resources/js/components/forms/Select.jsx resources/js/pages/team/Index.jsx resources/js/pages/admin/users/Index.jsx resources/js/pages/team/components/MembershipEditor.jsx resources/js/pages/team/components/UserForm.jsx && \
 git commit -m "Restrict workspace roles and add a read-only client directory"
```
