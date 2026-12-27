# MCP

Endpoint:

`/mcp/{workspace}`

Authentication:

People make their own token in a workspace under Settings, Claude access. It is shown once, ends after at most 180 days and asks for the password. The endpoint uses `auth:sanctum`, so clients must send a valid bearer token for a user who can access the workspace slug. OAuth is not offered: `laravel/mcp` builds it on Laravel Passport (`Registrar::oauthRoutes()`), a second token system next to Sanctum. The brief allows an API key or an OAuth token, so scoped tokens with an end date are used. Adding Passport is a business decision. The workspace slug is resolved only after the fixed `/mcp` namespace and inactive or missing workspaces fail without falling back to a default workspace.

Tools:

- `list_clients`
- `search_clients`
- `get_client`
- `create_client`
- `update_client`
- `list_client_documents`
- `link_google_doc`
- `list_tasks`
- `list_articles`, `get_article`
- `list_calendar`
- `list_inbox_messages` (without addresses and phone numbers)
- `get_performance_report`, `get_client_overview` (no prices)
- `get_client_ai_settings`, `set_client_ai_config`
- `list_competitors`, `add_client_competitor`
- `search_documents`, `get_document`, `create_google_doc`
- `create_task`, `update_task`, `log_time`, `get_time_totals`
- `create_article`, `save_article_draft`, `get_article_scores`. Saving always needs the `revision` that `get_article` or `create_article` returned, so a newer text is never overwritten
- `create_calendar_entry`, `update_calendar_entry`
- `list_writers`, `suggest_writer_for_client` (no contact details or pay)
- `list_keywords`, `get_keyword_gaps`
- `search_link_prospects`, `add_link_record` (websites that may link to a client, and the links obtained)
- `list_prompts` (Super Admin)

Each tool validates arguments, uses `TenantContext`, authorizes through Laravel policies, calls a domain service, and returns structured content. No generic SQL, shell, file, or arbitrary HTTP tools are exposed.

To add a tool, create a thin class under `app/Mcp/Tools/{Domain}` that extends `WorkspaceTool`, name its scope, add validation and policy checks, call an existing service method, and register it in `WorkspaceServer`.

List tools accept `page` and `per_page` (capped at 100). `link_google_doc` stores a Google Doc link record (it does not call Google APIs); `folder` is one of `seo`, `strategy`, `content`, `reports`, `other`.

## Left out on purpose

| Tools of the first brief | Reason |
| --- | --- |
| Approve, release, publish, delete, send email, proposals, outreach | A person does these in the portal. |
| Upwork, money, team costs, retainer amounts | Never through MCP. |
| `upload_file` | Files are checked on upload in the portal. |
| Google Sheets export, documents from a template | The sheet sync and `create_google_doc` cover them. |
| Connect Google, crawls, Semrush pulls | They need credentials or cost units. A person starts them. Saved figures can be read. |
| Generate calendar, suggest content, score, generate report, run prompt | Paid AI steps with a check by a person, in the portal. |
| Analytics, Search Console, calendar performance | `get_performance_report` and `list_calendar` give the figures. |
| Writer rankings, writer of the month | `list_writers` gives the figures. An Admin confirms in the portal. |

## Scopes

`App\Enums\McpScope` lists the 22 things a token can be used for. A token holds `mcp` and one `mcp:<scope>` for each choice. A tool that is not on the token is not listed and cannot be called. A scope only narrows: the policies and services still check the owner's role, permissions and client access at every call. Tokens from before scopes hold only `mcp` or `*`. They keep the first nine scopes; newer tools need a new token.

`McpTokenService` issues, lists and revokes. People manage their own tokens. A workspace Admin sees and revokes those of the workspace. A Super Admin sees and revokes all of them under Admin, MCP. Issuing and revoking are written to the activity log, without the token.

## List of calls

Every `tools/call` that reaches the server is kept in `mcp_calls`: person, token, workspace, tool, result (`ok`, `refused`, `failed`), time and duration. Of the arguments only record IDs are kept, never text. The owner sees their own calls under Settings, Claude access. A workspace Admin sees those of the workspace, a Super Admin all of them under Admin, MCP. `mcp:prune-calls` removes lines after `mcp_log_days` (180 by default, set by a Super Admin). A request with an expired or revoked token, or without membership, is refused before the server and is not on this list.

## Token boundaries

Sanctum bearer tokens must permit `mcp` (including wildcard). Regular tokens also require an exact `personal_access_tokens.workspace_id` match. Legacy tokens inherit their owner's original assignment. A detached regular token is denied even after membership is added. A platform token may remain unscoped for a Super Admin.

Pass `workspace: $workspace` to `$user->createToken('portal', ['mcp'], workspace: $workspace)`. Omitting the workspace for a regular account requires exactly one active internal workspace. Membership deactivation blocks subsequent calls. Removal deletes scoped tokens. Platform role transitions revoke all tokens. Client and action policies still run for each tool.

## Workspace roles

Client and Sales are excluded from MCP, including previously issued wildcard tokens. The Client directory is available only through the authenticated portal and its read-only session API. A client grant never enables a tool. Eligible internal roles include existing Employee memberships until explicitly changed. Each call rechecks the current workspace role and scope.

## Dynamic authorization

Each tool must use the same policies as the portal. Task listing needs operations.tasks.view. Listing client documents requires client access and operations.documents.view. Linking Google documents requires operations.documents.link. Downloads require their own policy. Existing tokens do not override revoked permissions. The MCP server has no Upwork tool. See [verification and rollout](global-permissions.md).
