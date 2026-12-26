# Roles and permissions

Role definitions live in `App\Enums\UserRole`. Seven roles are assignable. The platform role is stored on the global account. Each workspace membership has one independently assigned role and an active flag. Client grants narrow access within that workspace.

| Role | Administration | Clients | Tasks and content | MCP |
| --- | --- | --- | --- | --- |
| Super Admin (super_admin) | Platform and workspace registry | All authorized workspaces | Manage | With authorized token |
| Admin (admin) | Own team, grants and editable settings | All in this workspace | Manage | With scoped token |
| Sales (sales) | None, can open an empty workspace page | None pending approval | None | Denied |
| Team Leader (team_leader) | None | Explicit grants | Manage permitted work, no admin-only deletion | With scoped token |
| Writer (writer) and VA (va) | None | Explicit grants | Read permitted work, update assigned task status and edit assigned articles with client access | With scoped token |
| Client (client) | None | Granted names and websites only | None | Denied |
| Employee (employee, legacy only) | None | Explicit grants | Same current capabilities as Writer and VA | With scoped token |

## Approved Client directory

A Client may sign in to an active membership and switch between authorized workspaces. The dashboard and client pages show a directory. Only GET requests to dashboard, clients, clients/{slug}, api/clients and api/clients/{id} under that workspace are enabled. Both the grant and client must match the current workspace. Unshared records return 404. No grants yields an empty list. API records contain only `name` and `website_url`. HTTP(S) websites exclude query strings and fragments. Invalid URLs and URLs with embedded credentials are omitted from links.

All writes and internal routes are denied. This includes staff management, settings, notes, costs, task assignments, activity, integration status and credentials, documents, articles, reports and deliverables. A report folder or editorial approval does not establish external visibility. No deliverable access is approved. Future sharing requires explicit publication controls and separate approval.

## Sales proposal awaiting approval

The portal has clients and tasks. It has no workspace leads, prospects or opportunity pipeline. Outreach and reports are placeholder pages. The proposed scope is read-only names and websites of explicitly granted clients, plus assigned sales tasks and their status changes after a reliable sales classification exists. Exclude confidential fields, general task access, administration, integrations, files, MCP and reports. No part of this proposal is enabled. A Sales member can sign in and select the workspace, but sees only a landing page without business data. Every other workspace request returns 403.

## Internal access

- Internal non-admins see clients attached through `user_client_access` plus tasks assigned to or created by them. Client, Task and ClientDocument query scopes enforce internal access. Sales and Client cannot use historical assignments or existing grants to obtain internal access.
- Workspace admins manage only their current team's memberships and client grants. They cannot edit shared identity, credentials or global status or change their own role/status. A workspace Admin is optional, so the last one can be changed or removed by a Super Admin or another Admin. Membership changes lock the account first and then workspace rows in ascending ID order.
- A role in one workspace confers no rights in any other. The table describes the current membership. A disabled account, membership or workspace gives no access.
- Admins reach every client in their workspace through the role, with no `user_client_access` rows. Stored grants are kept but do not restrict them. Every action still needs its own permission.
- Only Super Admins manage the workspace entity, delete platform accounts and open `/admin`.

React receives page-level `abilities` and per-record `can` flags computed by these policies. They only decide which controls are shown; every request is authorized again on the server.

## Configured permissions

The introductory table describes default role boundaries. The [effective permission matrix](global-permissions.md) includes global revocation, protected team administration and article workflow limits. Only Super Admin can save or reset mappings. Internal contributors edit assigned drafts only and may submit for review. Sales has no approved capability. Client directory access can be revoked.
