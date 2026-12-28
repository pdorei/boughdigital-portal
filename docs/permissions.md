# Roles and permissions

Role definitions live in `App\Enums\UserRole`. Seven roles are assignable. The platform role is stored on the global account. Each workspace membership has one independently assigned role and an active flag. Client grants narrow access within that workspace.

| Role | Administration | Clients | Tasks and content | MCP |
| --- | --- | --- | --- | --- |
| Super Admin (super_admin) | Platform and workspace registry | All authorized workspaces | Manage | With authorized token |
| Admin (admin) | Own team, grants and editable settings | All in this workspace | Manage. Payment approval is off by default | With scoped token |
| Sales (sales) | None | None. Leads, proposal pages, send schedule and own inbox messages | None | Denied |
| Team Leader (team_leader) | None | Explicit grants | Manage permitted work, no admin-only deletion | With scoped token |
| Writer (writer) and VA (va) | None | Explicit grants | Read permitted work, update assigned task status and edit assigned articles with client access | With scoped token |
| Client (client) | None | Granted clients, in the client portal | Read own content plan, approve pieces or ask for changes | Denied |
| Employee (employee, legacy only) | None | Explicit grants | Same current capabilities as Writer and VA | With scoped token |

## Approved Client directory

A Client may sign in to an active membership and switch between authorized workspaces. The dashboard and client pages show a directory. For the directory, only GET requests to dashboard, clients, clients/{slug}, api/clients and api/clients/{id} under that workspace are enabled. Both the grant and client must match the current workspace. Unshared records return 404. No grants yields an empty list. API records contain only `name` and `website_url`. HTTP(S) websites exclude query strings and fragments. Invalid URLs and URLs with embedded credentials are omitted from links.

Internal routes are denied. This includes staff management, settings, notes, costs, activity, integration status and credentials, and the staff pages for tasks, documents and articles. A report folder or editorial approval does not make a file visible to a client.

## Client portal

Clients also reach `workspace.portal.*` pages and `/api/portal/*`. `ClientPortalService` builds every answer from a fixed list of fields and checks the client grant on each request.

- A piece is listed with its title and dates. Its text is sent only from client review onwards.
- A client can approve a piece or ask for changes while it is in client review.
- A task or document appears only when staff mark it visible to the client.
- Scores, internal comments, costs, prices and writer rates are never sent. Writer names are sent only when `show_writer_names` is on for that client.

## Sales

Sales reaches the dashboard, its profile, `workspace.features.*` pages and their APIs. Each page and API then needs its own permission, so Sales can open Sales, Inbox, Training and Updates. Client records, delivery, money and writer pages return 403. Converting a lead creates a client without commercial terms.

A Super Admin also opens Sales, Inbox, Action plans and Accounting from the platform menu (`/admin/sales`, `/admin/inbox`, `/admin/action-plans`, `/admin/accounting`). A picker chooses one active workspace, and all four pages remember that choice in the browser tab. Each is the workspace's own page and calls that workspace's own API (`/{workspace}/api/...`), so every check and the separation of workspaces stay the same. There is no separate platform API for this data, and no other role reaches these addresses. Links to clients, pieces and tasks open the chosen workspace. The Inbox count in the menu is what waits for this person in the chosen workspace.

These pages give no extra rights. A Super Admin reads, reassigns and answers messages, but a reply to a client waits in the outbox until the client's own Team Leader approves it; the email says who that is. Issuing invoices and approving writer payments need `money.payments.approve`, as in the workspace, and are logged there.

## Internal access

- Internal non-admins see clients attached through `user_client_access` plus tasks assigned to or created by them. Client, Task and ClientDocument query scopes enforce internal access. Sales and Client cannot use historical assignments or existing grants to obtain internal access.
- Workspace admins manage only their current team's memberships and client grants. They cannot edit shared identity, credentials or global status or change their own role/status. A workspace Admin is optional, so the last one can be changed or removed by a Super Admin or another Admin. Membership changes lock the account first and then workspace rows in ascending ID order.
- A role in one workspace confers no rights in any other. The table describes the current membership. A disabled account, membership or workspace gives no access.
- Admins reach every client in their workspace through the role, with no `user_client_access` rows. Stored grants are kept but do not restrict them. Every action still needs its own permission.
- Only Super Admins manage the workspace entity, delete platform accounts and open `/admin`.

React receives page-level `abilities` and per-record `can` flags computed by these policies. They only decide which controls are shown; every request is authorized again on the server.

## Configured permissions

The introductory table describes default role boundaries. The [effective permission matrix](global-permissions.md) includes global revocation, protected team administration and article workflow limits. Only Super Admin can save or reset mappings. Internal contributors edit assigned drafts only and may submit for review. Permissions added for 2027 and their defaults are in the [2027 matrix](2027-role-permission-matrix.md).
