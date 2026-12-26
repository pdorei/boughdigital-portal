# Multi-workspace implementation report

## Scope and access

Previously, each account stored one workspace and one role on users. A global login now has zero or more workspace_user memberships, each with one checked role and its own status. The unique pair prevents duplicates. Every workspace URL resolves its own context. Only the global Super Admin role grants platform access. Regular legacy fields never grant access. Global inactivity blocks every workspace.

Super Admins edit account details and a complete list of memberships. Team administrators can reuse an existing email and manage only their membership and its client grants. New team accounts use password recovery. Removing a membership preserves business history and other memberships. Changes lock the account and affected workspaces within a transaction, including command-line promotion. The original requirement to keep an active Admin was removed on 26 December 2026, see [current rules](global-permissions.md). The concurrency result below describes the earlier version.

Login checks intended destinations, then restores a permitted workspace or shows a chooser. The header changes dashboards with full navigation. MCP retains its existing route and shared policies. Regular tokens are scoped to one workspace, including wildcard tokens. No job, scheduler, storage path or business timezone change was required. The installer already creates a platform account without a workspace and refuses promotion of an existing regular account.

## Local verification

| Check | Result | Evidence |
| --- | --- | --- |
| PostgreSQL migration | PASS | Batch 18. Seven of seven assigned accounts matched by user ID, workspace ID and role. One platform account remained unassigned. No inconsistent client grants. |
| Preserved counts | PASS | 8 users, 2 workspaces, 2 clients, 2 grants, 1 task, 1 document, 42 activity entries, 0 articles and 0 time entries before and after. No live legacy tokens were present. Backfill of a legacy token and an inactive account ran in the test suite. |
| Chrome | PASS | Created and edited two memberships via the platform form. Logged in, selected a workspace and opened two tabs sharing a session. The team API returned 200 for Admin and 403 for Writer. Switching and browser Back restored the expected context. |
| Concurrent writes | PASS | Two independent PHP processes tried to deactivate the last two admins in a test workspace. One succeeded, the other failed validation. The suite also verifies lock contention from a second PostgreSQL connection. |
| Laravel HTTP and MCP | PASS | Tested team isolation, grant and token removal, login and intended destinations, platform access, token abilities and real bearer requests. |
| Automated tests | PASS | `php artisan test --compact` on boughdigital_testing, 399 tests and 3,004 assertions. |
| Routes | PASS | `php artisan route:list` listed 219 routes, including /mcp/{workspace}. |
| Vite | PASS | `npm run build` |
| Formatting | PASS | `vendor/bin/pint --test` and `git diff --check` |
| Production and external mail | NOT RUN | No deployment, production migration or live email was attempted. |

## Release and rollback

Follow the [cutover and recovery procedure](deployment.md#multi-workspace-cutover). Back up, pause writes, upload the matching application and frontend build, run pending migrations, compare assignments and grants, then reopen. Keep the membership schema once in use and repair forward. Never run old authorization code against changed memberships. Verify mail delivery before onboarding new team accounts. No new package is required.

## File inventory

Shared files contained pre-existing edits. Stage only the membership changes there. Review the existing README edits separately for possible credentials.

- Modified `AGENTS.md`
- Modified, shared `README.md`
- Modified, shared `app/Enums/ActivityEvent.php`
- Modified `app/Http/Controllers/Admin/Api/UserController.php`
- Modified `app/Http/Controllers/Api/UserController.php`
- Modified `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
- Modified `app/Http/Controllers/Pages/AdminPageController.php`
- Modified `app/Http/Controllers/Pages/WorkspacePageController.php`
- Modified `app/Http/Controllers/ProfileController.php`
- Modified `app/Http/Middleware/EnsureWorkspaceAccess.php`
- Modified `app/Http/Requests/Users/StoreUserRequest.php`
- Modified `app/Http/Requests/Users/UpdateUserRequest.php`
- Modified `app/Http/Resources/UserResource.php`
- Modified `app/Models/Client.php`
- Modified `app/Models/ClientDocument.php`
- Modified `app/Models/Task.php`
- Modified `app/Models/User.php`
- Modified `app/Models/Workspace.php`
- Created `app/Models/WorkspaceMembership.php`
- Modified `app/Policies/ClientAiConfigPolicy.php`
- Modified `app/Policies/ClientCompetitorPolicy.php`
- Modified `app/Policies/ClientDocumentPolicy.php`
- Modified `app/Policies/ClientIntegrationPolicy.php`
- Modified `app/Policies/ClientPolicy.php`
- Modified `app/Policies/Concerns/AuthorizesClientContent.php`
- Modified `app/Policies/TaskPolicy.php`
- Modified `app/Policies/UserPolicy.php`
- Modified `app/Policies/WorkspacePolicy.php`
- Modified `app/Services/Clients/ClientService.php`
- Modified `app/Services/Documents/DocumentService.php`
- Modified `app/Services/Installer/InstallerService.php`
- Modified `app/Services/Tasks/TaskService.php`
- Modified `app/Services/Users/UserService.php`
- Modified `app/Services/Workspaces/WorkspaceDeletionService.php`
- Modified `app/Support/Routing/HomePath.php`
- Modified `app/Support/Routing/ReservedWorkspaceSlugs.php`
- Modified, shared `app/View/Composers/PortalComposer.php`
- Modified `database/factories/UserFactory.php`
- Created `database/migrations/2026_12_24_000100_create_workspace_memberships.php`
- Modified `database/seeders/DevelopmentUserSeeder.php`
- Modified `docs/architecture.md`
- Modified, shared `docs/database.md`
- Modified `docs/deployment.md`
- Modified `docs/mcp.md`
- Created `docs/membership-upgrade.md`
- Modified `docs/permissions.md`
- Modified `docs/workspaces.md`
- Modified `resources/js/api/client.js`
- Modified `resources/js/components/layout/Topbar.jsx`
- Created `resources/js/components/layout/WorkspaceSwitcher.jsx`
- Modified `resources/js/pages/admin/users/Show.jsx`
- Created `resources/js/pages/team/components/MembershipEditor.jsx`
- Modified `resources/js/pages/team/components/UserForm.jsx`
- Modified `resources/js/pages/team/components/UserTable.jsx`
- Modified, shared `resources/js/router/index.jsx`
- Modified, shared `routes/console.php`
- Modified, shared `routes/web.php`
- Modified `tests/Feature/Admin/PendingMigrationsTest.php`
- Modified `tests/Feature/Core/TeamMembershipTest.php`
- Modified `tests/Feature/Security/McpToolsTest.php`
- Modified `tests/Feature/Security/WorkspaceIsolationTest.php`
- Created `tests/Feature/Users/MultiWorkspaceTest.php`
- Modified `tests/Feature/Users/UserCrudTest.php`

## Suggested commit

Select only membership hunks in shared files. Review any previously staged changes first. No files were staged or committed by this task.

```sh
git add -- AGENTS.md \
    app/Http/Controllers/Admin/Api/UserController.php \
    app/Http/Controllers/Api/UserController.php \
    app/Http/Controllers/Auth/AuthenticatedSessionController.php \
    app/Http/Controllers/Pages/AdminPageController.php \
    app/Http/Controllers/Pages/WorkspacePageController.php \
    app/Http/Controllers/ProfileController.php \
    app/Http/Middleware/EnsureWorkspaceAccess.php \
    app/Http/Requests/Users/StoreUserRequest.php \
    app/Http/Requests/Users/UpdateUserRequest.php \
    app/Http/Resources/UserResource.php \
    app/Models/Client.php \
    app/Models/ClientDocument.php \
    app/Models/Task.php \
    app/Models/User.php \
    app/Models/Workspace.php \
    app/Models/WorkspaceMembership.php \
    app/Policies/ClientAiConfigPolicy.php \
    app/Policies/ClientCompetitorPolicy.php \
    app/Policies/ClientDocumentPolicy.php \
    app/Policies/ClientIntegrationPolicy.php \
    app/Policies/ClientPolicy.php \
    app/Policies/Concerns/AuthorizesClientContent.php \
    app/Policies/TaskPolicy.php \
    app/Policies/UserPolicy.php \
    app/Policies/WorkspacePolicy.php \
    app/Services/Clients/ClientService.php \
    app/Services/Documents/DocumentService.php \
    app/Services/Installer/InstallerService.php \
    app/Services/Tasks/TaskService.php \
    app/Services/Users/UserService.php \
    app/Services/Workspaces/WorkspaceDeletionService.php \
    app/Support/Routing/HomePath.php \
    app/Support/Routing/ReservedWorkspaceSlugs.php \
    database/factories/UserFactory.php \
    database/migrations/2026_12_24_000100_create_workspace_memberships.php \
    database/seeders/DevelopmentUserSeeder.php \
    docs/architecture.md \
    docs/deployment.md \
    docs/mcp.md \
    docs/membership-upgrade.md \
    docs/permissions.md \
    docs/workspaces.md \
    resources/js/api/client.js \
    resources/js/components/layout/Topbar.jsx \
    resources/js/components/layout/WorkspaceSwitcher.jsx \
    resources/js/pages/admin/users/Show.jsx \
    resources/js/pages/team/components/MembershipEditor.jsx \
    resources/js/pages/team/components/UserForm.jsx \
    resources/js/pages/team/components/UserTable.jsx \
    tests/Feature/Admin/PendingMigrationsTest.php \
    tests/Feature/Core/TeamMembershipTest.php \
    tests/Feature/Security/McpToolsTest.php \
    tests/Feature/Security/WorkspaceIsolationTest.php \
    tests/Feature/Users/MultiWorkspaceTest.php \
    tests/Feature/Users/UserCrudTest.php && \
git add -p -- README.md app/Enums/ActivityEvent.php app/View/Composers/PortalComposer.php docs/database.md resources/js/router/index.jsx routes/console.php routes/web.php && \
git commit -m "Support independent workspace memberships and scoped access"
```
