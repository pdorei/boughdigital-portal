# MCP

Endpoint:

`/mcp/{workspace}`

Authentication:

The endpoint uses `auth:sanctum`, so clients must send a valid bearer token for a user who can access the workspace slug. OAuth can be added later if an MCP client requires it. The workspace slug is resolved only after the fixed `/mcp` namespace and inactive or missing workspaces fail without falling back to a default workspace.

Initial tools:

- `list_clients`
- `search_clients`
- `get_client`
- `create_client`
- `update_client`
- `list_client_documents`
- `link_google_doc`
- `list_tasks`

Each tool validates arguments, uses `TenantContext`, authorizes through Laravel policies, calls a domain service, and returns structured content. No generic SQL, shell, file, or arbitrary HTTP tools are exposed.

To add a tool, create a thin class under `app/Mcp/Tools/{Domain}`, add validation and policy checks, call an existing service method, and register it in `WorkspaceServer`.

List tools accept `page` and `per_page` (capped at 100). `link_google_doc` stores a Google Doc link record (it does not call Google APIs); `folder` is one of `seo`, `strategy`, `content`, `reports`, `other`.

## Token boundaries

Sanctum bearer tokens must permit `mcp` (including wildcard). Regular tokens also require an exact `personal_access_tokens.workspace_id` match. Legacy tokens inherit their owner's original assignment. A detached regular token is denied even after membership is added. A platform token may remain unscoped for a Super Admin.

Pass `workspace: $workspace` to `$user->createToken('portal', ['mcp'], workspace: $workspace)`. Omitting the workspace for a regular account requires exactly one active internal workspace. Membership deactivation blocks subsequent calls. Removal deletes scoped tokens. Platform role transitions revoke all tokens. Client and action policies still run for each tool.

## Workspace roles

Client and Sales are excluded from MCP, including previously issued wildcard tokens. The Client directory is available only through the authenticated portal and its read-only session API. A client grant never enables a tool. Eligible internal roles include existing Employee memberships until explicitly changed. Each call rechecks the current workspace role and scope.

## Dynamic authorization

Each tool must use the same policies as the portal. Task listing needs operations.tasks.view. Listing client documents requires client access and operations.documents.view. Linking Google documents requires operations.documents.link. Downloads require their own policy. Existing tokens do not override revoked permissions. The MCP server has no article or Upwork tool. See [verification and rollout](global-permissions.md).
