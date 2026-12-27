# Bough Digital Portal

Laravel MVC workspace SaaS foundation for `portal.boughdigital.com`.

Phase 1 includes workspace-aware authentication, roles, policies, clients, documents, tasks, activity logging, REST routes, the initial Laravel MCP endpoint, seed data, and tenant isolation tests.

Canonical development database: PostgreSQL

Canonical production database: PostgreSQL

Local PostgreSQL connection:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=boughdigital
DB_USERNAME=boughdigital
DB_PASSWORD=root
```

SQLite is not used for the primary development database or for the database-backed tenancy, API, and MCP test suite.

## Local Setup

```bash
php /tmp/composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
npm run build
```

## Development Database Safety

Do not run `php artisan migrate:fresh`, `php artisan migrate:refresh`, `php artisan db:wipe`, or truncate production/development data unless explicitly approved.

For normal migration updates, run:

```bash
php artisan migrate
```

After a production upload finishes, sign in as a Super Admin and open **Configuration → Database**. Refresh the status, review the pending Laravel migration files, then select **Run pending migrations** and confirm the upload is complete.

The FTP workflow builds the frontend before uploading. For a manual upload, run `npm ci` and `npm run build` locally, then upload `public_html/build` with the release so the Vite manifest and its assets come from the same build.

For non-destructive seed updates, run:

```bash
php artisan db:seed
```

To add missing standard local users while preserving existing accounts, run:

```bash
php artisan db:seed --class=DevelopmentUserSeeder
```

Create the first production super admin without hard-coded credentials:

```bash
php artisan bough:create-super-admin admin@example.com "Admin Name"
```

## Workspace membership

One login can open multiple workspaces. Use **Admin → Users → Workspace Memberships** to set each role, membership status and client assignments. The account status applies everywhere. Team administrators can add an existing email without changing the account. For new team accounts the email owner uses Forgot Password. Configure outgoing mail before onboarding.

**Roles.** Super Admin is platform only. The six workspace roles are Admin, Sales, Team Leader, Writer, VA and Client. Every active membership can be selected in the workspace switcher. Sales opens an empty page until features are approved for it. Client opens a read-only directory showing only the names and websites of explicitly assigned clients. Use the client selector on the membership to grant access. Without grants the directory is empty. Employee remains supported on existing memberships only. See [permissions and approval boundaries](docs/permissions.md).

After login, a permitted intended page takes priority. Otherwise a sole workspace with portal access opens directly. With several, the portal restores the last authorized workspace or shows `/choose-workspace`. Use the workspace button in the header to change dashboards. Each tab follows its own URL.

See [workspace access](docs/workspaces.md), [token scope](docs/mcp.md) and the [cutover guide](docs/deployment.md).

## Global workspace permissions

Active Super Admins can review, save and reset role grants under **Admin → Roles & Permissions**. Changes apply to every workspace on subsequent requests. See [permissions, rollout and rollback](docs/global-permissions.md).

## Super Admin Access

Super Admin is the platform-level role (`users.role = super_admin`). A Super Admin:

- has no workspace (`users.workspace_id` is `NULL`)
- must be active (`users.is_active = true`)
- lands on `/admin/dashboard` after signing in at `/login`, and is the only role that can manage `/admin/workspaces` and platform users

### Check who has Super Admin access

Read-only, safe to run against any database:

```bash
php artisan tinker --execute="App\Models\User::where('role', 'super_admin')->get(['id', 'name', 'email', 'workspace_id', 'is_active', 'last_login'])->each(fn (\$u) => print(json_encode(\$u).PHP_EOL));" < /dev/null
```

Check one account:

```bash
php artisan tinker --execute="echo json_encode(App\Models\User::where('email', 'you@example.com')->first(['id', 'email', 'role', 'workspace_id', 'is_active']));" < /dev/null
```

The account has working Super Admin access when the result shows `"role":"super_admin"`, `"workspace_id":null` and `"is_active":true`. `null` means no user has that email.

### Grant or restore Super Admin access

```bash
php artisan bough:create-super-admin you@example.com "Your Name"
```

The command asks for a password (at least 12 characters) and never stores it in shell history. It creates the account, or updates the existing one with that email.

Updating an existing account **resets its password, makes it Super Admin, removes all memberships and reactivates it**. Check the email first (see above) so you don't promote a workspace user by mistake.

On a fresh copy of the portal (no `.env`), the web installer at `/install` creates the first Super Admin instead.

### If sign-in doesn't reach `/admin/dashboard`

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| "These credentials do not match" | Wrong password, no user with that email, or the account is deactivated (`is_active = false`); all three show the same message | Check the account, then run `bough:create-super-admin` for that email to set a new password and reactivate it |
| Lands on a workspace dashboard, or `/admin` is refused | Role is not `super_admin` | Check the account, then run `bough:create-super-admin` for that email |

Never put real Super Admin emails or passwords in this README, `.env.example` or seeders.

## URLs

- Login: `/login`
- Platform admin: `/admin/dashboard`
- Workspace portal: `/{workspace}/dashboard`
- REST API: `/{workspace}/api/clients`
- MCP: `/mcp/{workspace}`

See `docs/` for architecture, tenancy, permissions, database, MCP, integrations, deployment and [interface](docs/ui.md) notes.

Upwork:
Public API Documentation:
https://www.upwork.com/developer/documentation/graphql/api/docs/index.html

Key:
<client ID: enter it on Admin → Connections, never in this file>

Secret: <client secret: enter it on Admin → Connections, never in this file>

Callback URL: https://portal.boughdigital.com/admin/upwork/oauth/callback

API USage: 500 per day


