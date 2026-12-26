# Bough Portal 2027 brief: gap summary

Review date: 24 December 2026. Full detail: `portal-gap-analysis.xlsx` (sheets: Summary, Architecture decisions, Requirements, Feature inventory, Prototype screens, Tasks, Remove impact, Questions for client).

**Inputs.** The developer brief (all text and its 6 tables) and the clickable prototype were read in full. The prototype source covers the per-role menus, all 28 screens, the 8 dashboard tabs, the 3 accounting tabs, the panels and every button handler. **The overview document (`Bough_Portal_overview_for_review.docx`) was not available.** The Delivery, People, Money and Reporting screens therefore come from the brief's scope and data model plus the prototype, and rows that rely on the prototype alone are marked *prototype only — confirm*.

## Overall gap

The current portal covers about a fifth of the brief:

- **What exists:** multi-workspace Laravel with roles, clients, tasks, documents, a basic content calendar, articles and scores, an Upwork proposal module (Super Admin only), an MCP server and an activity log.
- **What is missing:** Sales, the inbox and outbox, money and Xero, dashboards from GA4, Search Console and Semrush, the People module (writers, training, policies, updates), the client portal, notifications, the prompts table and AI cost logging.
- **Prototype screens:** of the 53 role × menu screens, **0 exist as designed**, 16 exist in part and 37 do not exist.

Rough sizing comes to **about 198 developer-days**. That compares with about 70 working days in the 14 weeks to go-live, and the work proposed for the 4-week core is about 65 days on its own. These sizes are estimates, not verified. Either the scope, the phasing or the team size needs agreeing.

| Count | KEEP | MODIFY | REMOVE | CREATE | Not mentioned — confirm |
|---|---|---|---|---|---|
| Requirements (188) | 5 | 54 | 0 | 129 | — |
| Current features (31) | 6 | 15 | 1 | — | 9 |
| Tasks (103) | — | 19 | 1 | 83 | — |

**Tasks by module (Create / Modify / Remove).**

| Module | C / M / R |
|---|---|
| Sales | 11 / 0 / 0 |
| Upwork | 0 / 1 / 0 |
| Content and delivery | 12 / 4 / 0 |
| Clients | 8 / 3 / 0 |
| Operations (inbox, outbox, action plans) | 6 / 0 / 0 |
| Tasks | 0 / 1 / 0 |
| Documents | 1 / 1 / 0 |
| People | 9 / 0 / 0 |
| Money | 7 / 0 / 0 |
| Reporting | 7 / 0 / 0 |
| Integrations and email | 10 / 0 / 0 |
| Notifications | 2 / 0 / 0 |
| Auth and security | 5 / 0 / 0 |
| AI (prompts, AI cost log) | 3 / 0 / 0 |
| Users and roles | 0 / 3 / 1 |
| Platform (navigation, dashboard, UI, audit, data model, MCP) | 2 / 6 / 0 |

## Architecture decisions needed before build (no decision taken here)

1. **Stack and hosting.** Options: rebuild in Next.js + Supabase, keep Laravel with hosted services, or a hybrid. Today the portal runs on file-upload hosting, uses a database queue run by cron, has no realtime and logs mail instead of sending it.
2. **Database-level permissions.** Postgres RLS added under the existing Laravel policies, or the policies alone with isolation tests.
3. **Roles.** Map today's roles to the brief's seven. Employee has no equivalent and covers 2 users. Sales and Client are new roles.
4. **Upwork placement.** The brief puts Upwork under Sales; today it is Super Admin only.
5. **Authentication.** Google sign-in for staff, magic links for clients, two-factor for admins: build them in Laravel or use a hosted identity provider.
6. **Email.** Send everything through the marketing@ Gmail account, or keep Gmail for conversations and use a separate sender for system mail and cold outreach.
7. **"The old portal".** What the overview's phrase refers to, and what has to be migrated from it.
8. **Content model** (raised by this review). One content_items table as in the brief, or keep calendar entries and articles separate.

## The 10 most important tasks

1. **NEW-005:** record the ARCH-1 to ARCH-8 decisions. Most other tasks depend on them.
2. **NEW-001 and NEW-002:** start Google OAuth verification and Meta/WhatsApp verification in week 1. These have the longest lead times.
3. **MOD-001 and REM-001:** move to the brief's seven roles and re-map the 2 Employee users. No accounts are deleted.
4. **NEW-036:** outbox. No email reaches a client without an approval record from that client's team leader.
5. **NEW-019:** Gmail API on marketing@, the shared inbox for sales and clients.
6. **MOD-009:** content item model (brief, draft and live URLs, word target, writer).
7. **MOD-010 and MOD-012:** the 11-step status flow with writer limits, and 5 × 20 scoring with AI on submit plus the team leader's score.
8. **NEW-029:** three-panel article editor. Live collaboration is a separate task, NEW-030.
9. **NEW-015 and NEW-035:** Client role and portal, with client Approve / Request changes.
10. **MOD-013:** Tasks become Action plans, including the orange "plan next month's content" row.

The general rules that run through everything are **NEW-008** (versioned prompts with a Verified flag) and **NEW-010** (AI cost logged per client).

## Open questions (full list: 29, in the workbook)

- **Q-01 / Q-18:** keep Laravel (with a move off file-upload hosting), or rebuild?
- **Q-02:** is Postgres RLS mandatory?
- **Q-03:** which brief role should each Employee user get?
- **Q-04:** should Sales own Upwork?
- **Q-05:** what is "the old portal"?
- **Q-06:** which modules make up the 4-week working core?
- **Q-07:** please send the overview document.
- **Q-09:** what is the Semrush API unit budget? The brief refers to an "open questions" section it does not contain.
- **Q-13:** how will boughdigital.com/p/… proposal pages be served?
- **Q-17:** keep or drop features the documents don't mention: content pillars, client AI config, social integrations, MCP, time entries, task priority, Database page?
- **Q-19:** should cold outreach go out from marketing@?
