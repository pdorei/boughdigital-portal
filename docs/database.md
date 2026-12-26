# Database

Initial schema corrections applied:

- `workspaces.slug` is unique and active/inactive state is indexed.
- `workspace_user` has a unique user/workspace pair, foreign keys to users and workspaces, one checked role, an independent active flag, timestamps and an index on workspace, role and status.
- `users.workspace_id` and regular `users.role` values are retained legacy data. New regular accounts use null and employee respectively to satisfy the old schema. Neither grants access. Only `super_admin` still has global meaning. `users.is_active` controls the whole account. `last_workspace_id` is a nullable navigation preference.
- The membership migration preserves each assigned role. Global inactivity remains on the account so reactivation restores previous access. Detached accounts stay detached. Invalid roles, assigned platform users and inconsistent client grants abort the transaction with row IDs. Only membership and token scope are backfilled.
- Workspace data tables include `workspace_id` where it materially improves isolation and query performance.
- Structured JSON data uses PostgreSQL `jsonb` columns where the Phase 1 schema stores settings, metadata, and audit details.
- Client child tables use foreign keys to `clients`; services and policies verify the parent client belongs to the active workspace.
- `documents` was added as the client document library requested by the brief.
- `activity_log` includes `source`, `ip_address`, `user_agent`, and `request_id` while avoiding secret fields.
- Token authentication uses Sanctum `personal_access_tokens`.

Migration order:

1. Workspaces, users, auth/session tables.
2. Personal access tokens.
3. Clients, client children, documents, task/time tracking, client access, audit log.

Later phases should add content, SEO, reporting, outreach, integration, and queue-specific tables in dependency order after this foundation is green.

## Upwork (platform level, no workspace)

Tables: `upwork_runs`, `upwork_jobs`, `upwork_job_decisions`, `upwork_proposals`, `upwork_api_usage`, `upwork_categories`, `upwork_samples`. Settings and OAuth tokens live in `platform_integrations` (provider `upwork`, credentials encrypted).

`2026_12_19_002000_create_upwork_categories`:

- `upwork_categories`: `name`, `slug` (unique, never changed), `enabled`, `sort_order`, `keywords` / `good_fit` / `not_a_fit` / `sample_tags` (jsonb lists), `description`, `proposal_guidance`, `filters` (jsonb, null = use the global Search settings), `combined_search`. Seeded with Content and Website (insert only; keywords taken from the old track settings).
- `upwork_jobs.upwork_category_id` (nullable, restrict on delete: a used category cannot be deleted) and `match_rule` (`filters` or `focus_country`). Existing jobs were mapped from `track` (`content` → content, `wordpress` → website); their `track` values were left unchanged. New jobs write the category slug to `track`.
- `upwork_runs.upwork_category_id` (one-category check, null = all), `requested_by`, `queued_at`, `compare_modes`. Run status gains `queued`.

`2026_12_18_001900_add_upwork_api_budget_and_proposal_type`:

- `upwork_api_usage`: one row per day (`day` unique, in `UPWORK_TIMEZONE`) with `calls` (every Upwork request), `discovery_calls` (search + job details) and `by_kind` (jsonb counts per kind: search, details, token, account, connection_test, schema_check, identity, submit). `UpworkApiBudget` increments it under a row lock before each request.
- `upwork_proposals.proposal_type` (nullable): the job type Upwork returned in the job details (`hourly` / `fixed`). Null when details were not fetched; such a proposal cannot be sent through the API.

`2026_12_20_002100_add_upwork_profile_samples_and_submission_fields`:

- `upwork_samples`: the work samples library for proposals (`title`, `format`, `tags` jsonb, `url`, `file_disk` / `file_path` / `file_name` / `file_mime` / `file_size` for an uploaded file on the private disk under `platform/upwork/samples/`, `result`, `client_safe` (indexed; only client-safe samples are given to Claude), `created_by` → users, null on delete). The file path is never returned by the API.
- `upwork_jobs.contract_type` (nullable): the job type from the job details. `upwork_proposals.proposal_type` is copied from it only.
- `upwork_proposals.approved_content_hash` (nullable, hidden): sha256 of the approved bid, cover letter and answers. Send to Upwork only sends content matching it, and the confirm token hash includes it.
- `upwork_proposals.sample_ids` (jsonb): the samples Claude was given for this draft.
- Proposal status gains `submission_unknown` (a string column, no schema change): the send may have reached Upwork. `submission_checked_at` / `submission_checked_by` now record who resolved it.
- The profile summary and won proposals are stored in the encrypted Upwork settings (`application_settings`, key `upwork`, section `profile`), not in a table.

`2026_12_20_002200_merge_upwork_hourly_floors` (data only): keeps one hourly floor. If `fit.min_hourly_rate` was stored, `search.min_hourly_rate` becomes the higher of the two (or the fit value when the search floor was empty) and the fit key is removed. Other settings are untouched; `down()` changes nothing.

Columns added by `2026_12_14_001800` (Claude-managed flow, superseded):

- Reused by Apply (`UpworkApplyService`): `submit_token_hash`, `submit_token_expires_at`, `submit_token_used_at` (single-use confirm token, hash only), `submission_started_at`, `submission_error`, `upwork_proposal_id`.
- Used again since `2026_12_20_002100`: `submission_checked_at`, `submission_checked_by`.
- Kept but unused (deliberately not dropped; nothing reads or writes them): `upwork_proposals.claude_session_id`, `claude_session_url`, `preview_bid`, `preview_connects`, `call_log`; `upwork_runs.fired_at`, `claude_session_id`, `claude_session_url`, `summary`, `call_log`.

## Role transition

Migration `2026_12_24_000200_extend_workspace_roles` replaces the PostgreSQL role check atomically. It accepts the six workspace roles plus historical `employee`. The unique pair and foreign keys remain unchanged. Super Admin is excluded. The migration never rewrites user or membership data. PostgreSQL rejects narrowing the check while Sales or Client assignments exist.

Identify legacy Employees with `workspace_user.role = 'employee'`. Regular `users.role` values have no authorization effect. Keep existing assignments until reviewed individually. An approved change should lock and check each exact user/workspace pair, log the old and new roles and verify client grants and status afterwards. No automatic mapping runs on deployment.

## Role grants

Migration 2026_12_24_000300 creates role_permissions. Its primary key is (role, permission). PostgreSQL checks both identifiers. Empty sets intentionally deny configurable actions. Never reseed them during deployment. See [release guidance](global-permissions.md).
