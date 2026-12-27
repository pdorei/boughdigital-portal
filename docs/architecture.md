# Architecture

Bough Digital Portal is one Laravel application serving the portal, the portal API, the MCP endpoint and (later) queues and integrations. React renders the UI; business rules live in Laravel services.

Runtime paths share the same services:

- Portal pages: route -> `Pages\WorkspacePageController` / `Pages\AdminPageController` -> policy -> minimal page data. Lists load through the portal API.
- Portal API (`/{workspace}/api/...`, session + CSRF): controller -> form request -> policy -> service (`ClientService`, `TaskService`, `DocumentService`, `UserService`) -> API resource.
- MCP (`/mcp/{workspace}`, Sanctum token): tool -> validator (shared rules) -> policy -> the same services -> the same API resources.
- Jobs and future integrations must call services, not controllers or MCP tools.

The portal API is not an external API. A token-authenticated external REST API should be added under its own versioned prefix using `auth:sanctum` without the `web` middleware group.

Every mutation goes through a service that writes an `ActivityEvent` via `ActivityLogger` (sensitive keys are redacted recursively).

## Portal 2027 services

- `Services/Delivery/DeliveryWorkflowService` is the only place that changes `articles.stage`.
- `Services/Messaging/OutboxService` is the only way to email a client, and `OutboundMail` is the only class that hands client or prospect mail to the mailer.
- `Services/Ai/AiService` is the only way to call Claude outside Upwork. Prompts come from the database.
- `Services/Notifications/PortalNotifier` creates portal notifications.
- `Support/Routing/WorkspaceFeatures` lists the permission that opens each page. The service behind the page authorizes again.

See [workflows](2027-workflow-documentation.md).

## Membership writes

The URL and request-scoped TenantContext identify the workspace. Policies use the membership for the owning workspace. The shared UserService handles the platform and team APIs transactionally and records changes in activity_log. Team responses include only the current membership and client grants.

The platform API accepts a `memberships` list with `workspace_id`, `role`, `is_active` and optional `client_ids` per row. Supplying the list replaces the set. Omit it for global-only changes. Legacy single-assignment requests are rejected when ambiguous. Team requests use the URL and a single role. Existing emails keep their identity and password. New team accounts start with an unknown random password and use email password recovery. Jobs must carry the business workspace explicitly.

## Role resolution

The static PHP enum separates assignable workspace roles, roles allowed into the portal and roles allowed into internal tools. PostgreSQL stores one assignment per account and workspace. The account, workspace, membership and requested operation are checked on the server. The React forms share a role selector generated from PHP. Legacy labels remain available in filters.

Client requests pass a route allowlist: the read-only directory and the client portal. In the directory, the page and API controllers call the same policy-authorized `ClientService::directory` method. It queries only granted names and websites. The client page uses a reduced bootstrap and separate React view. Internal task ownership, writer selectors, document access and client policies require internal access. Background work must resolve permissions from the job's workspace.

## Dynamic authorization

The role enum defines identity. PermissionRegistry defines supported workspace actions and approved eligibility. WorkspacePermissions resolves global PostgreSQL grants for the active membership at request time. Laravel policies combine these with record scope. PortalComposer and resources supply abilities to React. See [API, authentication and testing](global-permissions.md).
