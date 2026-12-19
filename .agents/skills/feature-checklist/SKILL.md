---
name: feature-checklist
description: Use when building, extending or fixing a portal feature (new page, CRUD, API endpoint, MCP tool, settings screen, row action). Walks the nine AGENTS.md inspection steps, extends existing code instead of duplicating it, gets Super Admin vs workspace authorization right, and checks React structure, API module, RowActions, toasts and loading states.
---

# Feature checklist

Rules: AGENTS.md → "Before Modifying Existing Code", "Architecture",
"Multi-Workspace Architecture", "Authorization", "React Frontend
Architecture", "Row Actions Standard", "Delete vs Remove".

## 1. Inspect first (do not assume the feature is missing)

1. routes — `routes/web.php`, `php artisan route:list --path=…`
2. controller — `app/Http/Controllers/…`
3. model — `app/Models/…`
4. policy — `app/Policies/…`, gates in `AppServiceProvider`
5. service — `app/Services/…`
6. React page/component — `resources/js/pages/…`, `components/…`
7. API module — `resources/js/api/…`
8. migrations/schema — `database/migrations/`, `php artisan db:table`
9. tests — `tests/Feature/…`

Extend what exists. One shared service serves Portal, API and MCP; no
parallel implementation per interface.

## 2. Authorization (server-side, always)

- **Platform (Super Admin)**: `/admin/...`, no workspace; workspaces, platform
  users, connections, Upwork. Workspace Admin must not reach these.
- **Workspace**: `/{workspace}/...` and `/{workspace}/api/...`; resolve the
  workspace and verify membership — never trust the slug. Scope every query
  to the workspace (and client access via `user_client_access`).
- Policies decide; React gets `abilities` / per-record `can` flags. No
  role→permission maps in JS. Hidden buttons are UX, not security.
- Related IDs in requests are checked against the owning workspace/client.

## 3. Backend shape

Controller: validate (FormRequest) → authorize → delegate to service → return
Resource. No credentials, secrets or storage paths in responses. Log important
mutations (`ActivityEvent`). Long external calls go to queued jobs with
explicit workspace context.

## 4. Frontend shape

- Page under `resources/js/pages/<feature>/`, split into `components/` when large; `app.jsx` stays bootstrap-only.
- HTTP only through `resources/js/api/<feature>.js` on the shared client (401/403/404/422/500 handled; 422 errors shown per field).
- Shared UI from `components/ui` and `components/forms` before writing new ones.
- Record actions → shared **RowActions** (⋮) menu; destructive last, danger style, ConfirmDialog. Page primary action → visible button.
- Delete vs Remove from Workspace vs Archive/Deactivate — pick the right one.
- Every mutation: loading state + disabled while pending (no double submit), success **toast**, visible error.
- Dates via `formatDate` / `formatDateTime` only. Select options from the bootstrap `options` payload.
- Works on desktop, tablet, mobile; keyboard, focus, aria-labels, Escape.

## 5. Verify

Schema change → `safe-migration`. Tests → `safe-testing`. Then runtime-check
create/view/edit/delete, authorization (wrong role → 403) and workspace
isolation (other workspace → 403/404). Finish with `final-report`.
