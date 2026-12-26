# Global workspace role permissions — audit and approval proposal

> Historical audit. Its Admin coverage recommendations were withdrawn on 26 December 2026: a workspace Admin is optional. See [current rules](global-permissions.md).

24 December 2026 · Phases 1 and 2 · Awaiting approval

## Decision

Keep the existing membership and token model. Add a PHP capability catalogue, global role grants in PostgreSQL, a shared resolver used by Laravel policies and a Super Admin editor. Start with the exact current access below. Preserve existing scope and ownership limits even when every available checkbox is selected. No application change is included in this review.

Two decisions affect existing behavior. Require an eligible Admin before a workspace becomes active. Separately decide whether assigned contributors should retain their current ability to change article status, publication metadata and assignment. The compatibility matrix preserves that ability pending a decision.

## Audit evidence

Inspected the working tree including pending membership, role and Upwork work. Read AGENTS.md, the CLAUDE.md reference, README and the architecture, permissions, database, workspace, MCP and deployment notes. Checked application, route, migration, factory, seeder, React and test references to roles, membership, authorization and client access. Verified installed PHP 8.5.10, Laravel 13.25.0, PostgreSQL 17.11, Sanctum 4.3.3, MCP 0.9.4, Horizon 5.48.3, React 19.2.8, Vite 8.2.1 and Tailwind 4.3.3. Horizon is installed. Running Redis and worker health were not tested.

### Local PostgreSQL snapshot

Read-only queries against boughdigital. No production data inspected.

| Measure | Result |
|---|---|
| Accounts | 8 active, including 1 global Super Admin |
| Active workspaces | 2, with 5 and 2 memberships respectively. Each has one active Admin |
| Memberships | 7 active, 7 distinct pairs, 7 distinct users, 0 duplicate pairs, 0 unmatched legacy workspace assignments |
| Effective roles | 2 Admin, 1 Team Leader, 1 Writer, 3 VA. No Employee, Sales or Client membership |
| Grants and tokens | 2 client grants, both consistent with membership and client workspace. 0 personal access tokens |
| Business baseline | 2 clients, 1 task, 1 document, 0 articles, 0 time entries, 44 activity rows, 0 Upwork jobs and 0 Upwork proposals |
| Migrations | Memberships applied in batch 18, extended roles in batch 19. No role permission table |

The development dataset has no multi-membership user or live bearer token to exercise. Verify those cases with isolated fixtures. The snapshot cannot establish production coverage.

### Existing architecture

- **Static permissions, dynamic membership.** `app/Enums/UserRole.php` defines seven assignable roles and legacy Employee. The only platform role is `super_admin` on users.role. Admin, Sales, Team Leader, Writer, VA and Client are `admin`, `sales`, `team_leader`, `writer`, `va` and `client`. User::roleInWorkspace resolves active membership. No regular global role or legacy workspace ID fallback. Super Admin access is evaluated separately.
- **Integrity.** workspace_user has user and workspace foreign keys, a unique pair, an index on workspace/role/active and a role check excluding super_admin. That check alone cannot reject a normal role attached to a platform account. UserService prevents this. user_client_access has three individual foreign keys, unique user/client and a workspace/user index. They do not enforce a matching composite membership or client workspace. Keep both query predicates and transaction validation. Recheck for inconsistent grants before cutover.
- **Employee.** Two historical account fields still say employee. UserService also writes employee as a placeholder for new ordinary accounts. Inventory actual workspace_user roles, never this placeholder, before any later retirement. Both approved conversions are already reflected in the memberships. No further mapping or deletion. Legacy memberships elsewhere retain frozen Writer/VA-equivalent behavior independent of later edits to those roles. Keep the enum, database check, filters and same-membership retention logic until a separate inventory and approval. Exclude Employee from creation, copying and configuration.
- **Access path.** Session and CSRF protect the portal API. ResolveWorkspace and EnsureWorkspaceAccess bind the URL to TenantContext and check role eligibility. Login considers a safe intended destination, then home routing, including last authorized workspace or chooser. Inactive accounts and ordinary users without an accessible workspace are denied. WorkspaceSwitcher uses full navigation, branding and role labels. The API client checks the page slug. last_workspace_id is a preference, never authorization. Preserve independent tabs and recheck intended paths when permissions change.
- **Administration.** Platform forms edit membership rows, exclude duplicates and filter grants by workspace. Team management reuses accounts by email without giving workspace administrators control of shared credentials, identity or global status. UserService locks the account then workspace rows in ID order. It guards self changes, promotion, removal, deactivation and deletion. Removal clears scoped tokens and grants while preserving history. Activity events cover membership lifecycle. syncClients lacks a dedicated before/after grant event.
- **Installer and maintenance.** InstallerService runs migrations and protects existing ordinary accounts from automatic promotion. The console promotion path uses UserService. UserFactory creates membership fixtures and DevelopmentUserSeeder sets memberships for new examples. Keep the installer, promotion checks and workspace factories. Never seed mappings from a development seeder or rewrite configured grants when upgrading.
- **Frontend.** PortalComposer, resources and Sidebar use abilities, record flags and PHP options. Role badges and the promotion form reference super_admin for display and selection. No general JS permission map found. Several internal links and dashboard queries assume internal access is sufficient. Document creation uses canManageTasks directly. Replace those assumptions when splitting permissions.

## Feature inventory

| Group | Implemented | Partial | Planned or absent |
|---|---|---|---|
| Sales | No general workspace sales module | Outreach placeholder only | Lead database, finder, AI proposal pages, general proposals, queue and sending schedule absent. Platform Upwork is separate |
| Delivery | Pillars, editorial calendar, article editor, writer assignment, score history and human score entry | AI scores can be recorded, no article scoring engine. Draft, review, approved, published and archived are editable states | Dedicated briefs, enforced review transitions, client approval, revision requests and VA upload absent |
| Operations | Tasks, document uploads, links, downloads, client access, competitors, client AI configuration and integration management | Tasks can track work but have no dedicated action-plan workflow | Inbox triage, email approvals, action plans and keyword reports absent |
| People | Global profile and workspace team administration | Personal date preferences, writer assignment and article score feedback cover parts of the need | Dedicated writer profiles, onboarding, writer preferences, matching, staff feedback, training, policies and updates absent |
| Money | No invoice or financial module found | Time entries exist as records with deletion safeguards | Xero, client and writer invoices, multi-currency calculations, AUD reports and revenue reporting absent |
| Reporting | Internal workspace counts and client summaries | Reports placeholder, GA4, Search Console and Semrush provider configuration/catalogue only | External reporting dashboards, live analytics reports, reviews, surveys and exports absent |

Keep Sales, People, Money and Reporting as labelled groups with no selectable actions until enforceable features exist. Team administration stays under Workspace Administration. Do not make global profile access depend on a workspace role. Existing placeholder pages confer no future permissions. New features require a registered action, corresponding policy and tests before any grant is enabled.

## Current and proposed default matrix

Each listed action expands to an individual identifier, for example `operations.documents.download`. Both columns describe effective access within existing boundaries. A = Admin, T = Team Leader, W = Writer, V = VA, C = Client. I = A/T/W/V. Legacy Employee follows the current V column only. A dash means no workspace grant. Sales has no grants and no portal access. Super Admin retains existing authorized platform and workspace operations outside this matrix.

| Capability prefix and actions | Current | Default | Mandatory limits |
|---|---|---|---|
| workspace.directory.view | C | C | Explicit client grants, sanitized name and website only |
| workspace.clients.view | I | I | A sees all in the workspace, other staff require grants |
| workspace.clients.create, update, delete | A | A | Preserve archive and history checks |
| workspace.members.view, add, update, deactivate, remove | A | A | Workspace only, protected management path, activation included in update |
| workspace.access.manage | A | A | Grants for this membership only |
| workspace.settings.view | I | I | Internal settings page |
| workspace.settings.update | A | A | Timezone and date formats only |
| workspace.activity.view | A | A | Workspace history |
| operations.client_activity.view | I | I | Visible client history only |
| operations.tasks.view | I | I | Client scope or creator/assignee exception. A sees all |
| operations.tasks.create, update | A,T | A,T | Validate client and assignee, update visible tasks only |
| operations.tasks.change_status | I | I | A/T on manageable tasks, others on assigned tasks only |
| operations.tasks.delete | A | A | Preserve time entries |
| operations.documents.view, download | I | I | Client scope, separate metadata from file access |
| operations.documents.upload, link, update | A,T | A,T | Client scope including Google Doc links |
| operations.documents.delete | A | A | Client and workspace match |
| operations.competitors.view, operations.ai_config.view, operations.integrations.view | I | I | Granted client, no credentials |
| operations.competitors.create, update, operations.ai_config.update | A,T | A,T | Competitor logo changes use update, reading logos uses view |
| operations.competitors.delete, operations.ai_config.delete | A | A | Client scope |
| operations.integrations.create, update, disconnect, delete | A | A | Disconnect currently shares update. Separate the actions while keeping Admin eligibility and hiding credentials |
| delivery.pillars.view, delivery.calendar.view, delivery.articles.view, delivery.scores.view | I | I | Client access, including internal history |
| delivery.pillars.create, update, delivery.calendar.create, update | A,T | A,T | Same client references |
| delivery.articles.create, delivery.scores.record | A,T | A,T | Human or supplied AI result, no inference operation |
| delivery.articles.edit, assign, change_status | I | I | A/T within client, W/V only on an assigned article with client access. See decision below |
| delivery.pillars.delete, delivery.calendar.delete, delivery.articles.delete | A | A | Preserve existing dependency checks |
| Platform, Upwork, financial transactions, external deliverables | — | — | Platform gates stay separate. No new features enabled |

The internal dashboard, switcher, self profile and sign-out remain baseline shell functions. Gate each dashboard count by its source permission. Keep Admin membership and grant recovery protected. The protected platform gate covers registry, branding, lifecycle, global accounts, database, monitoring, connections and proposed permission management. No workspace grant can enable those actions.

### Findings requiring care

1. **Article workflow.** ArticlePolicy::update allows assigned staff with client access. ArticleRequest and ArticleService::prepare accept assignment, status and publication fields through that same operation, including Approved and Published. This records a state, with no separate customer approval or external publishing action. Recommended separate change with approval only — allow assigned contributors to edit content and move draft to review, reserve assignment and approval/publication fields for Admin and Team Leader. Preserve current behavior until decided. Do not infer customer visibility from status.
2. **Admin coverage.** UserService guards the last existing Admin, but WorkspaceService::create defaults to active and update/setActive can activate without an Admin. Recommend inactive creation unless an eligible initial Admin is assigned atomically. Require an eligible Admin on activation, including generic update, under the same locks. Allow Super Admin to provision an inactive workspace. Verify installer and existing create flows explicitly.
3. **Secondary reads.** Losing a capability must also suppress related counts, search, form choices, activity details, article score summaries, document URLs and MCP payloads. Task visibility currently includes authors and assignees even without client grants. TaskResource includes client identity. Preserve the task exception without extending full client access. Review existing client identity display separately before reducing it.
4. **Coupled writes.** Check changed fields on both create and update. Task update can set status, document create accepts uploads and links, article creation can link calendar entries. Enforce each applicable capability even when using a broader endpoint. Client deletion can affect related records. Verify dependencies before allowing combinations of grants.

## Proposed implementation

### Schema and configuration

- Keep UserRole as the canonical role list. Add a PHP registry with stable slug, label, description, group, scope, configurability, approved defaults, dependencies and eligible roles. No arbitrary identifiers, per-user overrides, per-workspace templates or extra roles. Unknown keys fail closed.
- Add `role_permissions(role, permission, created_at, updated_at)` with a composite primary key and PostgreSQL check restricting role to the six workspace values. Rows represent enabled configurable grants globally. No workspace ID. Protect fixed capabilities in code. Validate all pairs against the registry on write and read. Keep the initial eligible set at the current approved scope. Super Admin may revoke and restore eligible actions. Broader eligibility needs explicit approval. Sales remains visible with no eligible actions. Client is limited to the directory. Revoking directory access must exclude that membership from login, intended routes and switching.
- Seed a frozen initial list once in an additive migration. An empty configured role stays empty. Never repopulate missing grants on boot or deploy. New capabilities default off unless approved in a versioned migration. Lock edits per role in a transaction, including empty sets, using a PostgreSQL transaction advisory lock. Compare a submitted revision derived from the sorted grants and catalogue version to reject stale saves. Log actor, role, old/new grants and save/reset event in activity_log in the same transaction. Log client grant ID changes with actor, workspace and subject. Keep secrets and contents out of logs.
- Add a dedicated active Super Admin gate for `/admin/roles` and its read, save and reset endpoints under `/admin/api/roles`. Display six workspace roles, locked protections, grouped descriptions, search, selected counts, module select/clear, unsaved changes, cancel, save, reset, confirmation and history. Warn that changes affect the role across all workspaces. Server validates the entire submitted set, including prerequisites and protected exclusions. Select All cannot override eligibility. Keep core Admin management and platform recovery fixed.

### Enforcement

1. Reuse the requested workspace and active membership. A shared permission service checks the registered action, role and grant. Policies still enforce workspace, client, ownership, assignment, workflow and visibility. Staff role checks that express capabilities move to this service. Structural boundaries remain fixed. No persistent permission cache. Revalidate subsequent requests and queued work using fresh state.
2. Apply checks to page entry, API actions, services used directly, query scopes, related resource fields and MCP. Replace the shared team/activity intended-path test with action-specific checks. Require view for dependent actions. Generate React navigation, options and record flags from the same checks. Do not accept client-supplied abilities.
3. Preserve Client GET-only dashboard and directory allowlist, exact workspace and client predicates, 404 for unshared records, and name plus sanitized HTTP(S) website projection. Continue denying notes, internal activity, scores, staff, invoices, reports, content and documents. Keep private immutable workspace storage and authorized download handling. A signed URL already issued remains valid until expiry.
4. Preserve `/mcp/{workspace}`, Sanctum bearer and existing `mcp` or wildcard ability. Require exact scope for regular tokens and preserve the existing unscoped platform exception only for Super Admin. No automatic token reassignment. Check each operation through the same policies. ListClientDocuments currently authorizes the parent client and needs a document view check too. Recheck active owner, workspace, membership, grants and role on each request. Removal revokes scoped tokens, inactivity blocks use. Reject Client and Sales. No new token abilities required of existing clients.
5. No financial grants or workflow changes. Future invoices must retain ownership, workspace, client, currency and approval checks. Financial exports, integration configuration and revenue require separate reviewed permissions. Never expose credentials through provider status or logs.

### Upwork boundary

Laravel registered 219 routes. All 39 paths containing upwork require authentication and the platform workspace creation gate. Of those, 32 additionally require manage-upwork and 7 require manage-platform-settings. UpworkPolicy requires an active Super Admin. This covers pages, jobs, search/checks, categories, samples, profile, proposals, approval, submission, OAuth, settings and usage-related operations. Shared connections, dashboard and navigation badges also require platform authorization. OAuth pulls single-use session state and compares it before exchange. No general proposals table, shared Sales list or Upwork MCP tool found.

Keep platform integrations, encrypted settings, dedicated Upwork tables, services and admin navigation isolated. Preserve DiscoverUpworkJobs, ScoreUpworkJob, GenerateUpworkProposal and ExpireUpworkItems. routes/console.php schedules discovery subject to automatic checking (currently disabled), expiry, stale check cleanup, OAuth keepalive and conditional database queue draining. No scheduled general proposal sender, workspace finance sync or reporting worker found. Keep system execution independent of browser sessions. Recheck initiating authority for sensitive user-triggered work where applicable. No Upwork grants in the registry, reset or bulk selection. Any future delegation needs a separate platform design.

## Affected files and verification plan

| Area | Expected touch points |
|---|---|
| New foundation | database/migrations/*_create_role_permissions.php, app/Services/Authorization/*, app/Enums/ActivityEvent.php, app/Providers/AppServiceProvider.php |
| Context and policies | app/Models/{User,Client,Task,ClientDocument}.php, app/Policies/* and Concerns/AuthorizesClientContent.php, app/Http/Middleware/EnsureWorkspaceAccess.php, AuthenticatedSessionController, HomePath |
| Resource enforcement | app/Http/Controllers/{Api,Pages}, app/Http/Requests, app/Http/Resources, app/Services/{Users,Workspaces,Clients,Content,Tasks}, document services, app/Mcp/Tools, app/View/Composers/PortalComposer.php |
| Editor | routes/web.php, new admin controller and requests, resources/js/pages/admin/roles, resources/js/api/roles.js, router/index.jsx, constants/routes.js, Sidebar and affected tabs/forms |
| Existing paths to regression-test | routes/ai.php, routes/console.php, InstallerService, factories, seeders, membership editor, WorkspaceSwitcher, platform and Upwork gates, OAuth and workers |
| Tests and guidance | tests/Feature/{Users,Security,Admin,Core,Auth,Runtime,Upwork}, InstallerTest, AGENTS.md, README.md and docs for architecture, permissions, API, authentication, workspaces, database, MCP, deployment and testing |

Before implementation, capture existing behavior in isolated tests. Add registry/default parity, empty-set persistence, stale edit, reset, unknown/forged permissions, role change, grant audit, lock contention, dashboard and nested payload checks. Exercise each role through pages, API and MCP, including former assignments and tokens. Test direct Upwork URLs and APIs for all six roles after bulk selection and reset. Use fake external providers. Test two browser tabs, switching, revocation without logout, inactive membership, final Admin and promotion races. Mark missing business workflows as unavailable rather than claiming coverage. Run PHP syntax, Pint, route registration, Vite build and the suite only against confirmed boughdigital_testing.

### Migration, release and rollback

1. Back up and inventory each target before change. Check pending migrations, membership uniqueness, active Admin counts, invalid platform memberships, grant consistency, Employee rows, business totals and token scope. The development membership backfill is complete. Never repeat it or infer new memberships from legacy columns. Older sites need the existing checked membership and role migrations first.
2. After approval, test incrementally on isolated PostgreSQL. Quiesce writes and queue workers during cutover. Apply only reviewed pending migrations, verify initial grant parity and all baseline counts, then switch matched code and assets and restart workers. Keep the existing file-upload and Super Admin database migration process for production. No automatic production deployment.
3. If parity fails before configuration changes, keep writes paused and return to the previous membership-aware release with additive tables intact. After revocations, old static policies could restore access. Keep affected endpoints closed and fix forward or restore a compatible release enforcing the saved grants. Never fall back to single-workspace code or overwrite later assignments. Retain legacy columns until separately approved.

## Verification for this review

PASS — installed versions, route registration and middleware inventory, read-only PostgreSQL schema, counts and integrity checks. Source inspection only for behavior. NOT RUN — application migration, PHP lint, Pint, build, automated regression, runtime and browser tests for the proposed design. No executable changes, external transactions, production actions or deployments.
