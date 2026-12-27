# Global role permissions

Implementation and release report · 24 December 2026, updated for Portal 2027 on 26 December 2026

The permissions added for 2027, and every current grant, are in the [2027 matrix](2027-role-permission-matrix.md). The verification, files and first matrix below describe the 24 December release.

## How to use the editor

An active Super Admin opens **Admin → Roles & Permissions** at `/admin/roles`. Select a workspace role, search by action, key or module and filter by selection. Expand a group and select or clear the displayed actions. Selecting a dependent action includes its required view. Clearing a view also clears dependent actions, including those in other groups. Review the unsaved count, cancel or confirm the change before switching roles. Reset restores the approved defaults for that role. Recent changes show the last ten saves and resets for that role.

**A save affects everyone with that role in every workspace.** Existing tabs may still display old controls until navigation or reload. The next request checks the new grants. There is no persistent user or permission cache. PHP reuses static catalogue definitions only. A link already signed for private storage remains usable until expiry.

## Architecture and limits

The [audit](permission-architecture-proposal.md) found fixed role checks on top of existing multi-workspace memberships. This release retains UserRole, workspace_user, user_client_access, last_workspace_id, token scopes, React workspace switching and the existing login flow. An account has one role per membership. Super Admin is a protected platform role. Legacy Employee stays readable with frozen compatibility grants and the same draft restrictions as other contributors. There were no Employee memberships to convert.

PermissionRegistry describes each action, scope, group, approved roles, dependency and configurability. WorkspacePermissions resolves active membership and role grants. Permissions may be withdrawn and restored only within the approved role limits. New capabilities require a registered key, policy enforcement, tests and an explicit migration for the database constraint. Do not add speculative grants. Team management and client grant administration remain protected for workspace Admins so a bulk clear cannot remove the recovery path. This includes a minimal client selection list for assignments even if full client record viewing is disabled.

Laravel policies enforce workspace, client and record restrictions in addition to role grants. The page bootstrap, navigation, client tabs and per-record flags follow backend abilities. Content fields, dashboard counts, secondary resources, filtered activity, score summaries, document links and file downloads are checked separately. A staff assignment can still permit viewing a task without granting access to its client. No switch to a different workspace can change an open tab's URL context.

### Authentication, API and MCP

- An active account, active workspace and active eligible membership are required for ordinary users. Login checks authorized intended routes, then the existing home and chooser logic. The last visited workspace is only a preference. Every active membership in an active workspace is listed in the chooser and switcher, whatever its role or permissions. A Sales or Client account without permissions opens a landing page without business data. Every page outside its own allowlist returns 403.
- The admin page and session API require the active Super Admin gate. GET `/admin/api/roles/{role}` returns available items, selected configurable keys, revision, role choices and history. PUT the complete configurable list as `permissions` with the same `revision`. POST `/admin/api/roles/{role}/reset` with the revision to restore defaults. Use the existing CSRF client. A stale save returns 409. Invalid, duplicate, ineligible or incomplete selections return 422. Platform and legacy roles are excluded.
- Writes take a PostgreSQL transaction advisory lock per role. The revision covers the role, catalogue and selected set. The transaction records actor, time, role and before/after keys in activity_log. Client grant changes log old/new IDs with workspace and user. No credentials are recorded.
- Portal routes and APIs resolve the URL workspace and apply the same rules as scoped MCP tools. Existing Sanctum tokens still require the mcp ability or wildcard and their original workspace scope. Adding a membership never extends an ordinary token. Inactivity blocks access and removal revokes scoped tokens. Client and Sales are excluded. No new external REST endpoints, article MCP or Upwork MCP tools were introduced.
- Directory responses (`/api/clients`) remain limited to explicitly granted names and sanitized websites. Client portal pages use their own API (`/api/portal/*`) with a fixed list of fields. Internal scores, comments, costs and unfinished text are never sent.

## Security corrections

**Workspace Admin is optional.** An earlier version required an active Admin in every active workspace. That rule was removed on 26 December 2026. Super Admins manage the platform and all workspaces, so a workspace can be created, activated, reactivated and kept active with only non-Admin members or no members. The last Admin can change role, be removed, deactivated, promoted or deleted under the ordinary rules. Nobody is promoted automatically and no workspace is deactivated for lacking an Admin. New workspaces are active by default and the initial Admin is an optional choice of an active non-platform account. Account and membership changes still run in transactions with account-first, ascending workspace locks. The last active Super Admin remains protected.

**Client scope and action permission are separate checks.** A user has exactly one role per workspace membership and may belong to several workspaces. The role always comes from the membership in the requested workspace.

- An active Admin membership reaches every client in that workspace, including new ones, without `user_client_access` rows. `UserRole::canAccessAllWorkspaceClients` defines this once. `User::canAccessClient`, the `visibleTo` query scopes and `User::assignableToClient` use it for the portal, API and MCP.
- Team Leader, Writer and VA need explicit grants. Client reaches granted clients only, through the client portal. Sales has the sales pages and its own inbox messages, and no client records.
- Reaching a client does not permit an action. If a Super Admin revokes `workspace.clients.update` from Admin, Admins can still open clients but cannot edit them.
- Changing a role to Admin creates no grants, and client selections submitted for an Admin are ignored. Stored grants are kept, do not restrict an Admin and apply again when the role changes. Without stored grants, a former Admin has no clients until some are assigned.
- Upwork stays Super Admin only.

**Article updates.** Assignment, publication URL and date, scoring and status changes require distinct permissions. Protected input is checked before persistence. Updates lock and reauthorize the current article. The existing statuses remain unchanged.

- Assigned Writers, VAs and legacy contributors with client access may edit draft content and submit it for review. They cannot edit submitted, approved or published work. Returning an article to draft permits further edits.
- Team Leaders with access can return review or approved work to draft, approve work in review, record scores, assign eligible writers, mark approved work published and archive work. There is no external publishing integration. Once an article is in delivery, only `DeliveryWorkflowService` moves it. The existing Admin direct publication path remains available when permitted.
- Score history and recording are separate from article editing. An AI score is a supplied result. Automatic scoring, client approval and the VA upload queue were added in 2027 and have their own permissions and steps. Generic article writes cannot set them. See [workflows](2027-workflow-documentation.md).
- Contributor clients that previously sent null assignment or publication fields must now omit them. The React form does this and receives allowed statuses from the server.

## Module boundaries

| Group | Available | Not built or not connected |
|---|---|---|
| Sales | Leads, import, proposal pages, schedule, lead finder dry run | Google Places, Semrush |
| Inbox | Messages, labels, client email with Team Leader approval | Gmail, WhatsApp, Upwork messages |
| Delivery | Planning, briefs, editor, scoring, client approval, upload queue, action plans | Google Docs, WordPress, live collaboration |
| Commercial | Terms, writer offers, client logins | — |
| Operations | Tasks, documents, client activity, competitors, client AI settings, integration records | Provider connections |
| People | Writer profiles, matching, training, policies, updates | Daily news pull |
| Money | Client and writer invoices, exchange rates, revenue | Xero |
| Reporting | Agency performance, keyword positions, satisfaction, surveys, AI costs | GA4, Search Console, Semrush |
| Client portal | Dashboard, content approval, action plan, requests, Ask Bough, survey, reports | — |

`Portal2027Grants` lists the 2027 permissions with their default roles. `OPTIONAL` holds those that a role may be given but does not receive by default. The migration has its own frozen copy, so a change to the list needs a new migration.

Upwork stays outside the registry and bulk selection. Dedicated platform tables, OAuth state checks, connections, credentials, job search, proposals, samples, usage, logs, queue and scheduler remain in their existing platform context. All 39 Upwork paths require platform gates. No workspace Sales or shared proposal listing was introduced. Workers continue through system authorization. Live providers and automated submissions were not exercised.

## Database and release

Only `2026_12_24_000300_create_role_permissions.php` was applied in this phase, in local PostgreSQL batch 20. The new table stores role, permission and timestamps with a composite primary key and checked identifiers. There are no changes to existing columns or business tables. Initialization uses a frozen baseline once. Re-running initialization leaves an existing table alone, including intentionally empty roles. The editor reset is the explicit way to restore defaults.

After migration the local database still had 8 accounts, 2 active workspaces with one eligible Admin each, 7 unique memberships and 2 matching client grants. There were 2 clients, 1 task, 1 document, 44 activity rows and no articles, time entries, Upwork jobs or proposals. No existing workspaces required promotion or deactivation. The new table had 117 distinct grants and zero Upwork grants.

1. Back up the target database, code and assets. Confirm the prerequisite membership and role migrations and review any other pending changes. Active workspaces do not need an Admin.
2. Use a controlled maintenance window. Pause ordinary traffic and queue consumption. Upload the matched release and Vite assets using the established [deployment process](deployment.md). Run reviewed incremental migrations via Admin → Database on file-only hosting. On shell environments use the standard incremental migration command. Do not run development seeders.
3. Verify counts, registered keys and default parity. Test the editor, session access, two workspace roles, MCP token scope, file access and Upwork denial. Restart persistent workers with current code and reopen traffic.
4. If cutover fails, keep traffic restricted. Retain the additive table and audit history. The migration refuses destructive rollback. Prefer a forward fix or restore a compatible release that enforces the saved grants and both security corrections. Returning to static policies can restore revoked access. Never collapse multiple memberships into a single legacy workspace. No production action was taken.

## Verification

Use only a confirmed isolated PostgreSQL testing database. Check phpunit.xml, the TestCase suffix guard, shell and testing overrides, cached configuration and the connected database before running tests. Use fake integrations. Never exercise live transactions.

| Check | Result |
|---|---|
| PHP syntax | PASS — 56 changed PHP files |
| Laravel Pint | PASS — vendor/bin/pint --test |
| PostgreSQL | PASS — additive migration and read-only integrity checks |
| Automated and security regression | PASS — php artisan test --compact, 414 tests, 3,316 assertions on boughdigital_testing |
| Frontend | PASS — npm run build |
| Route verification | PASS — 223 routes including four editor routes. All 39 Upwork paths retain platform authorization |
| Runtime | PASS — session API, dynamic grants, stale edits, reset, role restrictions, private data, MCP, Admin safeguards and article fields exercised by integration tests |
| Browser | PASS — local headless Chrome, Writer save/reset and history, initial Admin selector, simultaneous Admin and Writer dashboards and team API outcomes 200/403/200 |
| Live integrations, missing workflows and production | NOT RUN — outside this release |

Concurrency evidence covers lock contention using a second database connection, stale administrative operations and role revision conflicts. No sustained load test was run. Review query volume on larger policy-heavy lists before adding a request-local cache. Future external delivery requires explicit publication and visibility fields. Any extension of role eligibility or Upwork delegation requires separate review.

## Initial grant matrix (24 December)

Each row is a registered identifier. Yes denotes initial eligibility and grant. Protected capabilities are enforced in code. A checked action never overrides resource policy.

| Key | Admin | Sales | Team Leader | Writer | VA | Client | Configuration |
|---|---|---|---|---|---|---|---|
| `workspace.directory.view` | — | — | — | — | — | Yes | Editable |
| `workspace.clients.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `workspace.clients.create` | Yes | — | — | — | — | — | Editable |
| `workspace.clients.update` | Yes | — | — | — | — | — | Editable |
| `workspace.clients.delete` | Yes | — | — | — | — | — | Editable |
| `workspace.members.view` | Yes | — | — | — | — | — | Protected |
| `workspace.members.add` | Yes | — | — | — | — | — | Protected |
| `workspace.members.update` | Yes | — | — | — | — | — | Protected |
| `workspace.members.deactivate` | Yes | — | — | — | — | — | Protected |
| `workspace.members.remove` | Yes | — | — | — | — | — | Protected |
| `workspace.settings.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `workspace.settings.update` | Yes | — | — | — | — | — | Editable |
| `workspace.activity.view` | Yes | — | — | — | — | — | Editable |
| `operations.client_activity.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `operations.tasks.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `operations.tasks.create` | Yes | — | Yes | — | — | — | Editable |
| `operations.tasks.update` | Yes | — | Yes | — | — | — | Editable |
| `operations.tasks.delete` | Yes | — | — | — | — | — | Editable |
| `operations.tasks.change_status` | Yes | — | Yes | Yes | Yes | — | Editable |
| `operations.documents.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `operations.documents.upload` | Yes | — | Yes | — | — | — | Editable |
| `operations.documents.link` | Yes | — | Yes | — | — | — | Editable |
| `operations.documents.download` | Yes | — | Yes | Yes | Yes | — | Editable |
| `operations.documents.update` | Yes | — | Yes | — | — | — | Editable |
| `operations.documents.delete` | Yes | — | — | — | — | — | Editable |
| `operations.competitors.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `operations.competitors.create` | Yes | — | Yes | — | — | — | Editable |
| `operations.competitors.update` | Yes | — | Yes | — | — | — | Editable |
| `operations.competitors.delete` | Yes | — | — | — | — | — | Editable |
| `operations.ai_config.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `operations.ai_config.update` | Yes | — | Yes | — | — | — | Editable |
| `operations.ai_config.delete` | Yes | — | — | — | — | — | Editable |
| `operations.integrations.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `operations.integrations.create` | Yes | — | — | — | — | — | Editable |
| `operations.integrations.update` | Yes | — | — | — | — | — | Editable |
| `operations.integrations.delete` | Yes | — | — | — | — | — | Editable |
| `operations.integrations.disconnect` | Yes | — | — | — | — | — | Editable |
| `delivery.pillars.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `delivery.pillars.create` | Yes | — | Yes | — | — | — | Editable |
| `delivery.pillars.update` | Yes | — | Yes | — | — | — | Editable |
| `delivery.pillars.delete` | Yes | — | — | — | — | — | Editable |
| `delivery.calendar.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `delivery.calendar.create` | Yes | — | Yes | — | — | — | Editable |
| `delivery.calendar.update` | Yes | — | Yes | — | — | — | Editable |
| `delivery.calendar.delete` | Yes | — | — | — | — | — | Editable |
| `delivery.articles.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `delivery.articles.create` | Yes | — | Yes | — | — | — | Editable |
| `delivery.articles.edit` | Yes | — | Yes | Yes | Yes | — | Editable |
| `delivery.articles.assign` | Yes | — | Yes | — | — | — | Editable |
| `delivery.articles.submit` | Yes | — | Yes | Yes | Yes | — | Editable |
| `delivery.articles.approve` | Yes | — | Yes | — | — | — | Editable |
| `delivery.articles.publish` | Yes | — | Yes | — | — | — | Editable |
| `delivery.articles.review` | Yes | — | Yes | — | — | — | Editable |
| `delivery.articles.delete` | Yes | — | — | — | — | — | Editable |
| `delivery.scores.view` | Yes | — | Yes | Yes | Yes | — | Editable |
| `delivery.scores.record` | Yes | — | Yes | — | — | — | Editable |

## Files in this phase

Compared to the working tree after the audit. Earlier pending membership, role and Upwork changes are separate. Build artifacts are excluded.

### Created

- `app/Http/Controllers/Admin/Api/RolePermissionController.php` — Provide global role configuration
- `app/Services/Authorization/PermissionRegistry.php` — Register, resolve or manage role grants
- `app/Services/Authorization/RolePermissionService.php` — Register, resolve or manage role grants
- `app/Services/Authorization/WorkspacePermissions.php` — Register, resolve or manage role grants
- `app/Services/Content/ArticleWorkflow.php` — Enforce article field and workflow permissions
- `database/migrations/2026_12_24_000300_create_role_permissions.php` — Create the checked role grant table and frozen baseline
- `docs/global-permissions.md` — Implementation report, matrix and release plan
- `resources/js/api/roles.js` — Provide global role configuration
- `resources/js/pages/admin/roles/Index.jsx` — Provide global role configuration
- `tests/Feature/Security/DynamicPermissionsTest.php` — Exercise permissions and the optional workspace Admin

### Modified

- `AGENTS.md` — Document authorization and rollout requirements
- `README.md` — Document authorization and rollout requirements
- `app/Enums/ActivityEvent.php` — Record grant and security changes
- `app/Http/Controllers/Api/ActivityController.php` — Integrate permission or workspace access checks
- `app/Http/Controllers/Api/ArticleScoreController.php` — Enforce article field and workflow permissions
- `app/Http/Controllers/Api/ClientIntegrationController.php` — Integrate permission or workspace access checks
- `app/Http/Controllers/Api/DocumentController.php` — Integrate permission or workspace access checks
- `app/Http/Controllers/Auth/AuthenticatedSessionController.php` — Integrate permission or workspace access checks
- `app/Http/Controllers/Pages/AdminPageController.php` — Integrate permission or workspace access checks
- `app/Http/Controllers/Pages/WorkspacePageController.php` — Integrate permission or workspace access checks
- `app/Http/Middleware/EnsureWorkspaceAccess.php` — Integrate permission or workspace access checks
- `app/Http/Requests/Admin/StoreWorkspaceRequest.php` — Integrate permission or workspace access checks
- `app/Http/Requests/Content/ArticleRequest.php` — Enforce article field and workflow permissions
- `app/Http/Resources/ArticleResource.php` — Filter nested data or expose authorized actions
- `app/Http/Resources/ClientDocumentResource.php` — Filter nested data or expose authorized actions
- `app/Http/Resources/ClientIntegrationResource.php` — Filter nested data or expose authorized actions
- `app/Http/Resources/ClientResource.php` — Filter nested data or expose authorized actions
- `app/Http/Resources/ContentCalendarEntryResource.php` — Filter nested data or expose authorized actions
- `app/Http/Resources/ContentPillarResource.php` — Filter nested data or expose authorized actions
- `app/Http/Resources/TaskResource.php` — Filter nested data or expose authorized actions
- `app/Mcp/Tools/Documents/LinkGoogleDoc.php` — Apply document capabilities to tools
- `app/Mcp/Tools/Documents/ListClientDocuments.php` — Apply document capabilities to tools
- `app/Models/Client.php` — Integrate permission or workspace access checks
- `app/Models/ClientDocument.php` — Integrate permission or workspace access checks
- `app/Models/Task.php` — Integrate permission or workspace access checks
- `app/Models/User.php` — Integrate permission or workspace access checks
- `app/Models/Workspace.php` — Workspace memberships
- `app/Policies/ArticlePolicy.php` — Enforce action and record boundaries
- `app/Policies/ClientAiConfigPolicy.php` — Enforce action and record boundaries
- `app/Policies/ClientCompetitorPolicy.php` — Enforce action and record boundaries
- `app/Policies/ClientDocumentPolicy.php` — Enforce action and record boundaries
- `app/Policies/ClientIntegrationPolicy.php` — Enforce action and record boundaries
- `app/Policies/ClientPolicy.php` — Enforce action and record boundaries
- `app/Policies/Concerns/AuthorizesClientContent.php` — Enforce action and record boundaries
- `app/Policies/ContentCalendarEntryPolicy.php` — Enforce action and record boundaries
- `app/Policies/ContentPillarPolicy.php` — Enforce action and record boundaries
- `app/Policies/TaskPolicy.php` — Enforce action and record boundaries
- `app/Policies/UserPolicy.php` — Enforce action and record boundaries
- `app/Policies/WorkspacePolicy.php` — Enforce action and record boundaries
- `app/Providers/AppServiceProvider.php` — Register protected role management
- `app/Services/Clients/ClientService.php` — Integrate permission or workspace access checks
- `app/Services/Content/ArticleService.php` — Enforce article field and workflow permissions
- `app/Services/Content/ContentCalendarService.php` — Integrate permission or workspace access checks
- `app/Services/Documents/DocumentService.php` — Integrate permission or workspace access checks
- `app/Services/Tasks/TaskService.php` — Integrate permission or workspace access checks
- `app/Services/Users/UserService.php` — Record grant and security changes
- `app/Services/Workspaces/WorkspaceService.php` — Optional initial Admin and locked status changes
- `app/View/Composers/PortalComposer.php` — Integrate permission or workspace access checks
- `database/seeders/DevelopmentUserSeeder.php` — Create fixtures in one transaction
- `docs/architecture.md` — Document authorization and rollout requirements
- `docs/database.md` — Document authorization and rollout requirements
- `docs/deployment.md` — Document authorization and rollout requirements
- `docs/mcp.md` — Document authorization and rollout requirements
- `docs/permissions.md` — Document authorization and rollout requirements
- `docs/workspaces.md` — Document authorization and rollout requirements
- `resources/js/constants/routes.js` — Use effective backend abilities in the interface
- `resources/js/pages/admin/workspaces/components/WorkspaceForm.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/clients/components/ClientOverview.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/clients/components/ClientTabs.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/clients/components/content/ContentSection.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/clients/components/content/articles/ArticleManager.jsx` — Enforce article field and workflow permissions
- `resources/js/pages/clients/components/content/calendar/CalendarFormModal.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/clients/components/content/calendar/CalendarManager.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/clients/components/integrations/IntegrationTable.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/content/articles/Show.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/content/articles/components/ArticleForm.jsx` — Enforce article field and workflow permissions
- `resources/js/pages/dashboard/Dashboard.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/documents/components/DocumentManager.jsx` — Use effective backend abilities in the interface
- `resources/js/pages/tasks/components/TaskFormModal.jsx` — Use effective backend abilities in the interface
- `resources/js/router/index.jsx` — Register protected role management
- `routes/web.php` — Register protected role management
- `tests/Feature/Admin/WorkspaceCrudTest.php` — Exercise permissions and the optional workspace Admin

### Suggested commit

First isolate the prerequisite membership changes and start with an empty index. Select only the changes in this phase. Exclude unrelated edits and credentials.

```sh
git add -- app/Http/Controllers/Admin/Api/RolePermissionController.php app/Services/Authorization/PermissionRegistry.php app/Services/Authorization/RolePermissionService.php app/Services/Authorization/WorkspacePermissions.php app/Services/Content/ArticleWorkflow.php database/migrations/2026_12_24_000300_create_role_permissions.php docs/global-permissions.md resources/js/api/roles.js resources/js/pages/admin/roles/Index.jsx tests/Feature/Security/DynamicPermissionsTest.php && \
 git add -p -- AGENTS.md README.md app/Enums/ActivityEvent.php app/Http/Controllers/Api/ActivityController.php app/Http/Controllers/Api/ArticleScoreController.php app/Http/Controllers/Api/ClientIntegrationController.php app/Http/Controllers/Api/DocumentController.php app/Http/Controllers/Auth/AuthenticatedSessionController.php app/Http/Controllers/Pages/AdminPageController.php app/Http/Controllers/Pages/WorkspacePageController.php app/Http/Middleware/EnsureWorkspaceAccess.php app/Http/Requests/Admin/StoreWorkspaceRequest.php app/Http/Requests/Content/ArticleRequest.php app/Http/Resources/ArticleResource.php app/Http/Resources/ClientDocumentResource.php app/Http/Resources/ClientIntegrationResource.php app/Http/Resources/ClientResource.php app/Http/Resources/ContentCalendarEntryResource.php app/Http/Resources/ContentPillarResource.php app/Http/Resources/TaskResource.php app/Mcp/Tools/Documents/LinkGoogleDoc.php app/Mcp/Tools/Documents/ListClientDocuments.php app/Models/Client.php app/Models/ClientDocument.php app/Models/Task.php app/Models/User.php app/Models/Workspace.php app/Policies/ArticlePolicy.php app/Policies/ClientAiConfigPolicy.php app/Policies/ClientCompetitorPolicy.php app/Policies/ClientDocumentPolicy.php app/Policies/ClientIntegrationPolicy.php app/Policies/ClientPolicy.php app/Policies/Concerns/AuthorizesClientContent.php app/Policies/ContentCalendarEntryPolicy.php app/Policies/ContentPillarPolicy.php app/Policies/TaskPolicy.php app/Policies/UserPolicy.php app/Policies/WorkspacePolicy.php app/Providers/AppServiceProvider.php app/Services/Clients/ClientService.php app/Services/Content/ArticleService.php app/Services/Content/ContentCalendarService.php app/Services/Documents/DocumentService.php app/Services/Tasks/TaskService.php app/Services/Users/UserService.php app/Services/Workspaces/WorkspaceService.php app/View/Composers/PortalComposer.php database/seeders/DevelopmentUserSeeder.php docs/architecture.md docs/database.md docs/deployment.md docs/mcp.md docs/permissions.md docs/workspaces.md resources/js/constants/routes.js resources/js/pages/admin/workspaces/components/WorkspaceForm.jsx resources/js/pages/clients/components/ClientOverview.jsx resources/js/pages/clients/components/ClientTabs.jsx resources/js/pages/clients/components/content/ContentSection.jsx resources/js/pages/clients/components/content/articles/ArticleManager.jsx resources/js/pages/clients/components/content/calendar/CalendarFormModal.jsx resources/js/pages/clients/components/content/calendar/CalendarManager.jsx resources/js/pages/clients/components/integrations/IntegrationTable.jsx resources/js/pages/content/articles/Show.jsx resources/js/pages/content/articles/components/ArticleForm.jsx resources/js/pages/dashboard/Dashboard.jsx resources/js/pages/documents/components/DocumentManager.jsx resources/js/pages/tasks/components/TaskFormModal.jsx resources/js/router/index.jsx routes/web.php tests/Feature/Admin/WorkspaceCrudTest.php && \
 git commit -m "Configure workspace role permissions and enforce Admin and article safeguards"
```
