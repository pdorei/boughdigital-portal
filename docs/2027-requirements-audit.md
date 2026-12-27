# Portal 2027: requirements audit

> **Older report.** The current state is in the [completion tracker](2027-completion-tracker.md) and the [gap analysis](implementation-gap-analysis.md). Counts below were made before the stricter audit.

Status on 26 December 2026. Source: the developer brief in `docs/`, split into 188 requirements. The supplied brief ends in the middle of the list after “Clients”; anything written after that point is not covered here.

A requirement counts as verified only when its whole workflow was run in an automated test or in a browser. A step tested with fake answers from an outside service is not counted as verified for that service.

| Status | Requirements | Meaning |
|---|---|---|
| BUILT AND VERIFIED | 133 | The whole workflow ran in an automated test or a browser here |
| BUILT, AWAITING REAL SERVICE | 37 | Complete, tested with fake answers; needs one test with the real service |
| PARTIAL | 9 | A useful part works; the rest needs a decision, and in some cases an account |
| BLOCKED BY EXTERNAL DEPENDENCY | 1 | Applying for the accounts, which only their owner can do |
| AWAITING BUSINESS DECISION | 1 | Built, with one open question for you |
| AWAITING INFRASTRUCTURE | 1 | Complete here; needs a server |
| NOT APPLICABLE | 6 | A schedule, a routine, or a product the brief allows you to replace |
| **Total** | **188** | |

“Verified” means verified on this computer, with row-level security on. Nothing was tested in production.

What changed since the previous report is in [2027-implementation-progress.md](2027-implementation-progress.md).

## Where the parts are

The module name in the matrix refers to this table. Paths are under `app/` and `resources/js/`. `{ws}` is the workspace.

| Module | Files | Tables | Routes and APIs | Permissions | Tests |
|---|---|---|---|---|---|
| platform | bootstrap/app.php, config/portal.php, routes/console.php | all | — | — | full suite |
| ai | Services/Ai, Services/Anthropic, Admin/Api/OperationsController, pages/admin/operations | prompts, prompt_versions, ai_runs | /admin/operations; /admin/api/operations/*; …/api/reporting/ai-costs | manage-platform-settings (gate); reporting.ai_costs.view | AiAndRecordsTest |
| auth | Services/Auth, Http/Controllers/Auth, Middleware/RequireTwoFactorSetup, pages/auth | users, magic_links, sessions | /login, /client-login, /two-factor*, /auth/google* | none (identity) | SignInTest, Feature/Auth |
| roles | Enums/UserRole, Services/Authorization, Support/Routing/WorkspaceFeatures, constants/routes.js | role_permissions, workspace_user, user_client_access | every workspace route | see role matrix | RoleAccessTest, DynamicPermissionsTest, WorkspaceRoleTest |
| connections | Services/Connectors, Jobs/Connectors, Admin/ServiceConnectionController, Public webhook for WhatsApp, pages/admin/connections | platform_integrations, client_integrations, page_metrics | /admin/connections; /webhooks/whatsapp | Super Admin; per-client part: workspace Admin | ConnectorsTest |
| sales | Services/Sales, Api/Features/SalesController, Public/ProposalPageController, pages/sales | leads, lead_messages, lead_proposals, outreach_sends, sales_types, email_suppressions | /{ws}/sales; /{ws}/api/sales/*; /p/{slug}; /unsubscribe | sales.* | SalesTest |
| inbox | Services/Messaging, Api/Features/InboxController, Jobs/Messaging/TriageMessage, pages/inbox | inbox_messages, message_decisions, outbox_messages, outbox_approvals | /{ws}/inbox; /{ws}/api/inbox*, /api/outbox* | inbox.messages.*, inbox.outbox.* | OutboxApprovalTest, MessageDecisionTest, AiAndRecordsTest |
| notify | Services/Notifications/PortalNotifier, NotificationBell.jsx | user_notifications | /{ws}/api/notifications | own notifications only | RoleAccessTest, DeliveryWorkflowTest |
| plan | Services/Delivery/ActionPlanService, pages/delivery/ActionPlans.jsx, pages/portal/ActionPlan.jsx | articles, content_calendar_entries, tasks | /{ws}/action-plans, /action-plan; /api/delivery/plan, /api/portal/plan | delivery.action_plans.view, portal.action_plan.view | DeliveryWorkflowTest, ClientPortalTest |
| delivery | Services/Delivery, Api/Features/DeliveryController, Jobs/Delivery/ScoreArticle, pages/delivery | articles, article_transitions, article_versions, article_comments, article_scores | /{ws}/editor/{id}, /uploads, /my-work; /api/delivery/* | delivery.workflow.*, delivery.comments.*, delivery.uploads.* | DeliveryWorkflowTest |
| clients | Services/Clients, Api/ClientController, Api/Features/ClientProfileController, pages/clients | clients, client_commercials, client_contacts, client_access_details, document_types | /{ws}/clients*; /api/clients*, /api/client-figures | workspace.clients.*, commercial.* | ClientBookTest, RoleAccessTest |
| portal | Services/Portal/ClientPortalService, Api/Features/PortalController, layouts/PortalLayout.jsx, pages/portal | articles, surveys, ask_messages, inbox_messages, documents | /{ws}/dashboard, /content-plan, /action-plan, /requests, /ask, /survey, /client-reports; /api/portal/* | portal.* | ClientPortalTest |
| people | Services/People, Api/Features/PeopleController, pages/people | writer_profiles, training_modules, training_results, policies, policy_versions, policy_reads, news_items, update_sources | /{ws}/writers, /training, /updates, /my-work; /api/people/* | people.* | RoleAccessTest, ClientBookTest |
| money | Services/Money, Api/Features/MoneyController, pages/accounting, views/public/invoice.blade.php | invoices, invoice_lines, fx_rates, writer_invoices, writer_invoice_events | /{ws}/accounting, /my-pay; /api/money/* | money.* | MoneyTest, ClientBookTest |
| report | Services/Reporting, Api/Features/ReportingController, pages/reporting, pages/dashboard | tracked_keywords, keyword_positions, client_metrics, surveys, client_reviews | /{ws}/performance, /reviews, /dashboard; /api/reporting/* | reporting.* | ReportingTest, ClientPortalTest |
| upwork | Services/Upwork, Http/Controllers/Admin (Upwork) | upwork_* | /admin/upwork/* | manage-upwork (Super Admin only) | Feature/Upwork |
| ui | resources/css/app.css, components/ui, docs/ui.md | — | all pages | — | page audit, 8 widths |

## What depends on what

1. Roles, permissions and client grants come first; every module checks them.
2. A client needs a Team Leader before any email to that client can be approved.
3. Commercial terms come before writer offers, retainers and invoices. Exchange rates come before issuing invoices in another currency.
4. A Team Leader score comes before client review, client approval before upload, and upload before publication figures.
5. Imported positions come before performance pages and keyword reports.

## Matrix

“Before” is what existed when this work began.

### Scope

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-001 | §Summary and scope | One system to win, write, approve, deliver, bill and report on all content work; agency runs without Robert day to day | Partial | platform | PARTIAL | Sales, delivery, approval, billing and reporting run in one portal. The connections to Google, Xero, WhatsApp and WordPress are written. | Real accounts, and the open points of REQ-073, 099, 119 and 142. | Accounts, decisions |
| REQ-002 | §Summary and scope | Working core in 4 weeks, full go-live in ~14 weeks from 5 January 2027 | n/a | — | NOT APPLICABLE | A schedule, not a feature. | — | — |
| REQ-003 | §Summary and scope | Prototype is the screen reference; where brief and prototype differ, the brief wins; sample data is layout only | n/a | ui | BUILT AND VERIFIED | Built from the brief; the prototype was used for screens only. | — | — |
| REQ-004 | §Out of scope | Out of scope Q1 2027: public sign-up, SaaS billing for other agencies, mobile apps, publishing to non-WordPress CMSs, replacing Xero | n/a | — | NOT APPLICABLE | Out-of-scope items were not built. | — | — |

### Stack

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-005 | §Build approach table | App: Next.js + Tailwind + shadcn/ui (preferred) | No | — | NOT APPLICABLE | Laravel, React and Tailwind kept. The brief allows Laravel, and your instructions require the existing stack. | — | — |
| REQ-006 | §Build approach table | Database, auth, files, realtime: Supabase (Postgres) | Partial | — | NOT APPLICABLE | PostgreSQL, Laravel auth and Laravel storage kept instead of Supabase. | — | — |
| REQ-007 | §Build approach table | Background jobs: Trigger.dev or Inngest (Semrush pulls, sends, Upwork polling, reports, invoices, reminders) | Partial | platform | BUILT AND VERIFIED | Laravel database queue and scheduler run scoring, triage, proposals, outreach, invoice reminders and keyword reports. | Semrush pulls (not connected). | Semrush |
| REQ-008 | §Build approach table | AI: Claude API — Sonnet for volume, Opus for strategy and audits | Partial | ai | BUILT, AWAITING REAL SERVICE | Claude calls go through one service with a model per prompt. | Tested with fake answers only. | Anthropic key and budget |
| REQ-009 | §Build approach table | Editor: Tiptap with comments and live collaboration | No | delivery | BUILT AND VERIFIED | Tiptap editor with autosave, versions, comments and several people writing at once. | — | A server that runs Node.js for the last part |
| REQ-010 | §Build approach table | Hosting: Vercel + Supabase cloud — no servers to manage | No | — | NOT APPLICABLE | Your hosting is file upload only, as documented in deployment.md. | — | — |
| REQ-011 | §Build approach table | Email: Gmail API on marketing@boughdigital.com, one shared account | No | inbox | BUILT, AWAITING REAL SERVICE | Approved email leaves through the connected Gmail account and stays in its conversation. New mail is read every minute, once each. | A live mailbox. | Google Workspace account |
| REQ-012 | §Build approach | Laravel acceptable if auth, storage, realtime and queues use hosted services | Partial | platform | AWAITING INFRASTRUCTURE | Laravel with Redis, Horizon, Reverb, a collaboration server and S3 support. All run on this computer; S3 only with a stand-in. | A server with a shell. Release, backup and server files are prepared in deploy/. | Hosting |

### General rules

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-013 | §General rules; §Data model | Every record carries workspace_id, created_at, updated_at, created_by | Partial | platform | BUILT AND VERIFIED | Every workspace table has workspace_id and timestamps. Tables people write to record who created the row. | — | — |
| REQ-014 | §General rules | Permissions enforced in the database (row-level security), not only hidden in UI | Partial | platform | BUILT AND VERIFIED | 268 rules on 67 tables. Active in the local database since 26 December 2026. Not on in production. | — | — |
| REQ-015 | §General rules | Every prompt in a Prompts table, versioned, admin-editable; official prompts carry Verified flag | No | ai | BUILT AND VERIFIED | Every prompt is in the table, each versioned, editable and markable as verified by a Super Admin. | Workspace Admins cannot edit prompts, because prompts are shared by all workspaces. | — |
| REQ-016 | §General rules | Every AI call logged with prompt version, model, tokens, cost and client; AI spend per client | Partial | ai | BUILT AND VERIFIED | Each call stores prompt version, model, tokens, cost, client and user. Cost per client is under Accounting. | — | — |
| REQ-017 | §General rules | Every status change and approval logged: who, when, from what to what | Partial | platform | BUILT AND VERIFIED | article_transitions, outbox_approvals, writer_invoice_events and activity_log record who, when, from and to. | — | — |
| REQ-018 | §General rules | All Google Docs, Sheets and Drive folders created in marketing@boughdigital.com | No | — | BUILT, AWAITING REAL SERVICE | A brief or draft becomes a Google Doc in the connected account, in a folder for the client. Tracker sheets are read and written. | A live account. | Google Workspace account |

### Layout

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-019 | §Layout rules | Pages grow down, never sideways; no horizontal scrolling at any width | No | ui | BUILT AND VERIFIED | No page scrolls sideways at the 8 tested widths. | — | — |
| REQ-020 | §Layout rules; prototype CSS .stack @1240px (line 98) | Wide tables combine related fields into one cell; below ~1,240px tables become stacked rows with labels | No | ui | BUILT AND VERIFIED | Tables become labelled cards when their container is narrow. | — | — |
| REQ-021 | §Layout rules | Side-by-side panels only when both fit, otherwise stack full width | Partial | ui | BUILT AND VERIFIED | Panels stack when they do not fit. | — | — |
| REQ-022 | §Layout rules | Report tables show 25–30 rows by default with Show more | Partial | ui | BUILT AND VERIFIED | Report tables show 25 rows and a Show more button. | — | — |

### Money rules

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-023 | §Money rules | All totals, reports and dashboards in AUD | No | money | BUILT AND VERIFIED | All totals are in AUD at each invoice’s fixed rate. | — | — |
| REQ-024 | §Money rules | Each client has an invoice currency (AUD, EUR, USD, GBP); invoices go out in it | No | money | BUILT AND VERIFIED | AUD, EUR, USD and GBP per client and invoice. | — | — |
| REQ-025 | §Money rules | FX rates pulled from Xero every Monday, stored by week; convert at issue-week rate; rate shown next to AUD figure | No | money | AWAITING BUSINESS DECISION | Weekly rates are stored and fixed on the invoice at issue. The portal can read the missing week by itself from the European Central Bank; this is off. A Super Admin can always enter rates. | Which source counts. As far as known, Xero has no address for exchange rates. | Your decision |

### Roles

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-026 | §Roles and permissions table | Super admin: can — Everything; approves client invoices, writer payments, policies, verified prompts | Partial | roles | BUILT AND VERIFIED | Super Admin approves invoices, writer payments, prompts and platform settings. | — | — |
| REQ-027 | §Roles and permissions table | Admin: can — All clients, users, settings, commercials, sources, sales types; cannot — Approve payments (unless granted) | Partial | roles | BUILT AND VERIFIED | Admin reaches all clients and settings. Payment approval is off by default. | — | — |
| REQ-028 | §Roles and permissions table | Sales: can — Lead database, proposal queue, lead finder, send schedule, sales replies in shared inbox; cannot — Client commercials, writer pay, accounting, delivery | No | roles | BUILT AND VERIFIED | Sales has leads, proposals, finder, schedule and lead replies, and no client money or delivery. | — | — |
| REQ-029 | §Roles and permissions table | Team leader: can — Own clients only on every page; approves every email to their clients; sees writer rate they can offer; cannot — Client price, margin, Xero, other TLs' clients, sales pipeline unless switched on | Partial | roles | BUILT AND VERIFIED | Team Leaders see only granted clients, approve client email and see the writer offer, never the price or margin. | — | — |
| REQ-030 | §Roles and permissions table | Writer: can — Own assignments, editor (Writing and Submitted only), feedback, onboarding, training, policies, updates, own pay and invoice upload; cannot — Client commercials, other writers, client contact details | Partial | roles | BUILT AND VERIFIED | Writers see their own work, feedback, training and pay. Client contacts and prices are hidden. | — | — |
| REQ-031 | §Roles and permissions table | VA: can — Upload queue, VA tasks, training, updates; cannot — Commercials, inbox | Partial | roles | BUILT AND VERIFIED | VAs have the upload queue, tasks, training and updates. | — | — |
| REQ-032 | §Roles and permissions table | Client: can — Own dashboard, content plan, approvals, action plan, requests, Ask Bough, survey; cannot — Internal notes, costs, AI scores, writer names (toggle per client) | No | roles | BUILT AND VERIFIED | Clients have their own portal. Internal notes, scores, costs and writer names are not sent. | — | — |
| REQ-033 | §Roles and permissions | Seven roles; a user has one role; team leaders scoped to own clients on every page | Partial | roles | BUILT AND VERIFIED | Seven roles, one per workspace membership, with Team Leader client scope. | — | — |

### Roles — menus

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-034 | Prototype navs (lines 314-321) | Admin menu: Overview · Sales: Lead database, Proposal queue, Find new leads · Operations: Inbox, Action plans · Delivery: Clients, Editorial calendar, Article editor, Documents, Content types · Performance: Dashboards, Accounting, Reviews and surveys · Team: Writers, Training, Updates, Settings | Partial | roles | BUILT AND VERIFIED | Grouped menu including Editorial calendar and Content types. | — | — |
| REQ-035 | Prototype navs (lines 314-321) | Sales menu: Sales overview, Lead database, Proposal queue, Find new leads, Inbox, Updates (no Upwork item in prototype — brief puts Upwork under Sales) | Partial | roles | BUILT AND VERIFIED | Sales menu built. Upwork stays Super Admin only, as you instructed. | — | — |
| REQ-036 | Prototype navs (lines 314-321) | Team leader menu: My team, Inbox, Action plans, Clients, Editorial calendar, Article editor, Documents, Content types, Dashboards, Reviews and surveys, Writers, Training, Updates | Partial | roles | BUILT AND VERIFIED | Team Leader menu including Editorial calendar and Content types. | — | — |
| REQ-037 | Prototype navs (lines 314-321) | VA menu: Upload queue, Training, Updates | Partial | roles | BUILT AND VERIFIED | Upload queue, tasks, training and updates. | — | — |
| REQ-038 | Prototype navs (lines 314-321) | Writer menu: My work, Article editor, My feedback, Onboarding, Training, Updates, My pay | Partial | roles | BUILT AND VERIFIED | My work holds the editor, feedback and onboarding; My pay is separate. | — | — |
| REQ-039 | Prototype navs (lines 314-321) | Client menu: Dashboard, Content, Action plan, Requests, Ask Bough, Survey | No | portal | BUILT AND VERIFIED | All six entries, plus Reports. | — | — |
| REQ-040 | Prototype navs first item per role; render() (line 649) | Each role lands on its own home page (Overview, Sales overview, My team, Upload queue, My work, client Dashboard) | No | roles | BUILT AND VERIFIED | Sales opens the sales page, clients open their portal, and staff home pages list what waits for that person. | — | — |

### Auth

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-041 | §Roles — Login | Email + password login for everyone | Yes | auth | BUILT AND VERIFIED | Existing login kept. | — | — |
| REQ-042 | §Roles — Login | Google sign-in for staff | No | auth | BUILT, AWAITING REAL SERVICE | Sign-in for known staff of one domain. It never creates an account. | A live sign-in. | Google client ID, secret, domain |
| REQ-043 | §Roles — Login | Magic link for clients | No | auth | BUILT, AWAITING REAL SERVICE | One-time links for client accounts, 15 minutes, no hint whether an account exists. | Covered by automated tests; not received as a real email. | Mail delivery |
| REQ-044 | §Roles — Login | Two-factor for admins | No | auth | BUILT AND VERIFIED | Authenticator codes and one-use recovery codes, checked in the browser. | Not forced yet. Set PORTAL_REQUIRE_TWO_FACTOR=true to force it for Admins. | — |

### Data model

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-045 | §Data model table | Table users: name, email, phone, slack, location, role, team_leader_id, hours_per_week, status | Partial | people | BUILT AND VERIFIED | users plus writer_profiles and workspace_user hold these fields. | — | — |
| REQ-046 | §Data model table | Table clients: name, website, country, industry, status (New/Active/Paused/Archived), source, dates, billing_model, invoice_currency, prices, margin_pct, word_allowance, team_leader_id, lead_writer_id, delivery_method, show_writer_names | Partial | clients | BUILT AND VERIFIED | Fields on clients; prices in client_commercials so they load only for permitted people. | — | — |
| REQ-047 | §Data model table | Table client_sources, sales_types: name, active | No | sales | BUILT AND VERIFIED | sales_types is used for both lists. | — | — |
| REQ-048 | §Data model table | Table leads: company, website, country, city, industry, sales_type, contact, email/contact form, traffic, keywords, gap, est_value, status, owner_id, last_contact | No | sales | BUILT AND VERIFIED | leads | — | — |
| REQ-049 | §Data model table | Table lead_messages: direction, channel, body, attachments, sent_at, sent_by | No | sales | BUILT AND VERIFIED | lead_messages with files. | — | — |
| REQ-050 | §Data model table | Table proposals: lead_id, slug, html, semrush_snapshot, views, last_viewed | No | sales | BUILT AND VERIFIED | lead_proposals; content is stored as text, not HTML. | — | — |
| REQ-051 | §Data model table | Table send_queue: lead_id, step, scheduled_at, sent_at, status | No | sales | BUILT AND VERIFIED | outreach_sends | — | — |
| REQ-052 | §Data model table | Table messages: channel (Upwork, email, WhatsApp, portal), from, address, body, ai_category, assigned_to, attachments, status | No | inbox | BUILT AND VERIFIED | inbox_messages with files. | — | — |
| REQ-053 | §Data model table | Table outbox: client_id, to, subject, body, attachments, drafted_by, approver_id, status (Waiting/Approved/Held/Sent) | No | inbox | BUILT AND VERIFIED | outbox_messages and outbox_approvals | — | — |
| REQ-054 | §Data model table | Table notifications: user_id, text, link, read_at | No | notify | BUILT AND VERIFIED | user_notifications | — | — |
| REQ-055 | §Data model table | Table keywords: keyword, volume, kd, intent, cpc, client_position, competitor_positions, cluster, gap_type | No | report | BUILT AND VERIFIED | tracked_keywords with cost per click, competitor positions, topic and gap type, filled from a file. | — | — |
| REQ-056 | §Data model table | Table content_items: title, type, keywords, word_target, due, status, writer_id, brief_doc_url, draft_doc_url, live_url, expected_volume | Partial | delivery | BUILT AND VERIFIED | Articles hold these fields, with links to the brief and draft documents and expected searches. | — | — |
| REQ-057 | §Data model table | Table versions, comments: body, author, anchor, resolved | No | delivery | BUILT AND VERIFIED | article_versions and article_comments | — | — |
| REQ-058 | §Data model table | Table scores: ai or tl, structure, grammar, eeat, uniqueness, brief, total, tier, notes | Partial | delivery | BUILT AND VERIFIED | article_scores with five categories, total, tier and notes | — | — |
| REQ-059 | §Data model table | Table tasks: title, type, owner_id, status, due, hours, source | Partial | plan | BUILT AND VERIFIED | tasks with type, source and client visibility; hours in time entries | — | — |
| REQ-060 | §Data model table | Table documents, document_types: type, url or file, verified, prompt_id, visibility | Partial | clients | BUILT AND VERIFIED | document_types with approval and a chosen prompt; documents with type and visibility. | — | — |
| REQ-061 | §Data model table | Table access_details: service, status (Granted/Requested/Not needed), login (encrypted), notes | No | clients | BUILT AND VERIFIED | client_access_details, encrypted | — | — |
| REQ-062 | §Data model table | Table metrics_daily: date, url, clicks, impressions, position, sessions, conversions, keywords_ranked | No | report | BUILT, AWAITING REAL SERVICE | Visits, clicks, impressions, position and enquiries are kept per day and per page, read daily or imported from a file. | Live figures. | GA4 and Search Console access |
| REQ-063 | §Data model table | Table invoices, invoice_lines: number, client_id, date, due, currency, subtotal, gst, total, aud_total, fx_rate, status, paid_date, xero_id | No | money | BUILT AND VERIFIED | invoices and invoice_lines | — | — |
| REQ-064 | §Data model table | Table fx_rates: week_start, currency, rate_to_aud | No | money | BUILT AND VERIFIED | fx_rates | — | — |
| REQ-065 | §Data model table | Table writer_invoices: writer_id, month, calculated, uploaded_file, uploaded_total, difference, status | No | money | BUILT AND VERIFIED | writer_invoices and writer_invoice_events | — | — |
| REQ-066 | §Data model table | Table writer_preferences: user_id, item (sector, content type, length, tone, audience, goal), rating 1–10, favourite_drink | No | people | BUILT AND VERIFIED | writer_profiles.preferences and favourite_drink | — | — |
| REQ-067 | §Data model table | Table training_modules, quiz_results, policies, policy_reads: content, verified, version, read_at | No | people | BUILT AND VERIFIED | training_modules, training_results, policies, policy_versions, policy_reads | — | — |
| REQ-068 | §Data model table | Table news_items, accepted_sources: url, type (website, LinkedIn, Google News), summary, tags | No | people | BUILT AND VERIFIED | news_items and update_sources | — | — |
| REQ-069 | §Data model table | Table surveys, reviews, review_requests: nps, answers, stars, text, date | No | report | BUILT AND VERIFIED | surveys and client_reviews; review requests are outbox emails | — | — |
| REQ-070 | §Data model table | Table prompts, ai_runs: name, version, verified, text, model, tokens, cost | No | ai | BUILT AND VERIFIED | prompts, prompt_versions, ai_runs | — | — |

### Integrations

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-071 | §Integrations table | Claude API: Briefs, drafts, scoring, triage, proposals, reports, Q&A, training modules. Note: Log cost per client | Partial | ai | BUILT, AWAITING REAL SERVICE | Briefs, drafts, scoring, triage, proposals, follow-ups, training and Ask Bough. Each works without Claude or says why it cannot. | Tested with fake answers only. Keyword reports use fixed text. | Anthropic key and budget |
| REQ-072 | §Integrations table | Semrush API: Keyword databases, competitors, gaps, position tracking, prospect data. Note: Budget API units (brief refers to 'open questions' that are not in the document) | No | report | BUILT, AWAITING REAL SERVICE | Positions, competitors, prospect figures and keyword gaps, with a monthly unit limit. | Real answers. | Semrush key and unit budget |
| REQ-073 | §Integrations table | Upwork API: Job feed, proposals, contract rooms, messages. Note: Confirm proposal submission scope | Partial | upwork | PARTIAL | Job search, drafts and confirmed submission, Super Admin only, unchanged. | Reading and sending Upwork messages. The project’s own Upwork rules exclude them. No live call was made. | Your decision, Upwork scope |
| REQ-074 | §Integrations table | Google Workspace (marketing@): Gmail send/receive, Drive, Docs, Sheets. Note: OAuth verification 2–6 weeks | No | inbox | BUILT, AWAITING REAL SERVICE | Gmail, Drive, Docs and Sheets through one connected account. | A live account. | Google Workspace account |
| REQ-075 | §Integrations table | GA4 and Search Console: Dashboards, ROI, content performance. Note: Client grants access to Bough account | No | report | BUILT, AWAITING REAL SERVICE | Figures are read every day for each client with a property set, and corrected later when Google corrects them. | Live figures. | Access from each client |
| REQ-076 | §Integrations table | Google Sheets: Two-way sync with client trackers. Note: Per-client sheet ID and column mapping | No | plan | BUILT, AWAITING REAL SERVICE | Sheet and calendar follow each other every 15 minutes, with a column name per client. Nothing is deleted on either side. | A real tracker. | Google Workspace account |
| REQ-077 | §Integrations table | Xero API: Client invoices (multi-currency), payment status, writer bills, weekly FX. Note: Bough org only | No | money | BUILT, AWAITING REAL SERVICE | Issued invoices and approved writer invoices go to Xero as drafts when a person asks. Payments are read back every hour. Rates: see REQ-025. | A test organisation in Xero. | Xero app |
| REQ-078 | §Integrations table | WhatsApp Business Cloud API: Client requests in, replies out. Note: Needs Meta business verification | No | inbox | BUILT, AWAITING REAL SERVICE | Signed messages arrive by webhook. Replies wait for the Team Leader and leave within the 24 hours WhatsApp allows. | A live number. | Meta business verification |
| REQ-079 | §Integrations table | WordPress REST API: Optional direct upload. Note: VA upload stays default | No | delivery | BUILT, AWAITING REAL SERVICE | An approved piece can be put on the client’s site as a draft. It never goes live from the portal. VA upload stays the default. | A real site. | Application password per client |
| REQ-080 | §Integrations table | Google Places / Maps API: Lead finder. Note: Plus website crawl for contact emails and forms | No | sales | BUILT, AWAITING REAL SERVICE | Search, reading of each website for a contact address or form, no duplicates. Only the place ID is kept from Google. | A real search. | Google Places key |
| REQ-081 | §Integrations table | Slack: Team notifications. Note: Existing workspace | No | notify | BUILT, AWAITING REAL SERVICE | Copies to one Slack channel, by personal choice. Tested with fake answers. | A live message. | Slack webhook address |
| REQ-082 | §Integrations | Start every integration approval in week 1 (Google and Meta verification are slowest) | n/a | — | BLOCKED BY EXTERNAL DEPENDENCY | What each application needs is in external-credentials-checklist.md. | The applications themselves. Only the owner of the accounts can make them. | Account owner |

### Notifications

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-083 | §Notifications and approvals | Nothing goes to a client without their team leader's approval | No | inbox | BUILT AND VERIFIED | Outbox approval by the client’s own Team Leader, checked again at sending and by a database trigger. | — | — |
| REQ-084 | §Notifications and approvals | Every hand-off notifies the next person in the portal, optional Slack or email copy | No | notify | BUILT, AWAITING REAL SERVICE | Each hand-off creates a portal notification, with optional copies by email and Slack. | A live email and Slack message. | Mail account, Slack |
| REQ-085 | §Notifications table | Event 'Piece assigned' → notify Writer: Appears in their pipeline | No | delivery | BUILT AND VERIFIED | Writer notified. | — | — |
| REQ-086 | §Notifications table | Event 'Writer submits' → notify Team leader, writer: AI check runs, piece lands in Needs your approval | No | delivery | BUILT AND VERIFIED | Check runs, then the Team Leader is notified. | — | — |
| REQ-087 | §Notifications table | Event 'TL sends back for revisions' → notify Writer: Back in writer's pipeline with comments | No | delivery | BUILT AND VERIFIED | Writer notified; the piece and comments return. | — | — |
| REQ-088 | §Notifications table | Event 'TL sends to client' → notify Client: Into outbox first if anyone else drafted it | No | delivery | BUILT AND VERIFIED | Client notified; the email waits in the outbox. | — | — |
| REQ-089 | §Notifications table | Event 'Client requests changes' → notify Team leader, writer: Status Revisions, client note attached | No | delivery | BUILT AND VERIFIED | Team Leader and writer notified; the client note is a comment. | — | — |
| REQ-090 | §Notifications table | Event 'Client approves' → notify Team leader, VA: Piece joins VA upload queue | No | delivery | BUILT AND VERIFIED | Team Leader and VA notified; the piece joins the upload queue. | — | — |
| REQ-091 | §Notifications table | Event 'VA marks live' → notify Team leader, client: Live URL saved, tracking starts | No | delivery | BUILT AND VERIFIED | Team Leader and client notified; the address is saved. | — | — |
| REQ-092 | §Notifications table | Event 'Email to client drafted by non-TL' → notify Team leader: Waits in outbox: Approve and send, edit, attach, or Hold | No | inbox | BUILT AND VERIFIED | Team Leader notified; approve, edit, attach or hold. | — | — |
| REQ-093 | §Notifications table | Event 'Lead replies' → notify Sales: Lead moves to Replied, AI drafts a reply | No | inbox | BUILT AND VERIFIED | Sales notified, lead moved to Replied and planned emails cancelled. | — | — |
| REQ-094 | §Notifications table | Event 'Invoice overdue 7, 14, 21 days' → notify Robert: Reminder drafted for approval | No | money | BUILT AND VERIFIED | Admins and Super Admins notified at 7, 14 and 21 days; a reminder is drafted. | — | — |
| REQ-095 | §Notifications table | Event 'Writer invoice uploaded' → notify Robert: Shown against calculated amount | No | money | BUILT AND VERIFIED | Admins notified; shown against the calculated amount. | — | — |
| REQ-096 | §Notifications table | Event 'New or updated policy' → notify All staff it applies to: Must mark as read | No | people | BUILT AND VERIFIED | Everyone in the audience is notified and has to confirm each version. | — | — |

### Admin overview

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-097 | §Admin overview | Pieces completed today / last 7 days / this month vs previous period | No | report | BUILT AND VERIFIED | Today, 7 days and month to date, compared with the same point before. | — | — |
| REQ-098 | §Admin overview | New sales this month (contracts won and monthly value) | No | report | BUILT AND VERIFIED | Won leads and monthly value; leads without a value are counted separately. | — | — |
| REQ-099 | §Admin overview | Income vs costs by month for the year in AUD (income Xero, costs writer invoices and bills) | No | report | PARTIAL | Income from issued invoices; costs from writer pay and costs entered by month. | Whether the figures must come from Xero. Both together would count twice. | Your decision |
| REQ-100 | §Admin overview | Writer output table: pieces, words, invoice to date, cost per word, average score | No | report | BUILT AND VERIFIED | Pieces, words, cost, cost per word and average score. | — | — |
| REQ-101 | §Admin overview | Compare two writers side by side (pieces, words, cost, cost/word, cost/piece, score, on-time, hours/week), better figure marked | No | report | BUILT AND VERIFIED | Two writers side by side with the better figure marked, including on time and hours a week. | — | — |

### Sales

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-102 | §Sales | Lead database: table (default) and board by status (Proposal ready, Sent incl. Opened, Replied, Meeting, Won) | No | sales | BUILT AND VERIFIED | Table and board. | — | — |
| REQ-103 | §Sales | Lead statuses: Queued, Proposal ready, Sent, Opened, Replied, Meeting, Won, Lost | No | sales | BUILT AND VERIFIED | All eight statuses. | — | — |
| REQ-104 | §Sales | Filter by sales type, country, status + free-text search; sales types admin-editable | No | sales | BUILT AND VERIFIED | Search, status, country and sales type filters; Admins edit the types. | — | — |
| REQ-105 | §Sales | Lead table cells: company/website/city/country; sales type; industry; contact + email or form; Semrush traffic/keywords/gap; proposal link + views; status + message count; last contact + owner | No | sales | BUILT AND VERIFIED | Combined cells as described. | — | — |
| REQ-106 | §Sales | Lead side panel with tabs Messages, Details, Proposal | No | sales | BUILT AND VERIFIED | Side panel with messages, details and proposal. | — | — |
| REQ-107 | §Sales | Won leads convert to a client in one click (data, messages, documents) | No | sales | BUILT AND VERIFIED | One click creates the client and contact and brings messages, files and the proposal along. | — | — |
| REQ-108 | §Sales | Import existing agency database (1,560) as Agency outbound with extra fields | No | sales | BUILT AND VERIFIED | CSV and Excel import with preview, matching and duplicate removal. The supplied file was imported in the test database: 1,560 rows, 1,559 leads, 1 duplicate. It has no email addresses. | — | — |
| REQ-109 | §Sales | All sales email through marketing@; one shared thread per lead | No | sales | BUILT, AWAITING REAL SERVICE | One thread per lead. Sending from the marketing mailbox is written. | A live mailbox. | Google Workspace account |
| REQ-110 | §Sales | AI drafts each reply; edit, attach, send from portal or mark as sent elsewhere | No | sales | BUILT, AWAITING REAL SERVICE | AI draft, editing, files, sending or marking as sent elsewhere. | Real AI output and real email. | Anthropic key, mail account |
| REQ-111 | §Sales | Proposal page per lead: Semrush data + AI website review (no Screaming Frog crawl) | No | sales | BUILT, AWAITING REAL SERVICE | Page per lead from Semrush figures, a review of the website and the lead’s own figures. Says what was not available. | Real answers from both services. | Semrush, Anthropic key |
| REQ-112 | §Sales | AI plan: what we found, gaps, quick wins, 90-day plan, Book a call | No | sales | BUILT, AWAITING REAL SERVICE | Findings, gaps, quick wins, 90-day plan and booking link. | AI text tested with fake answers only. | Anthropic key |
| REQ-113 | §Sales | Private non-indexed URL (e.g. boughdigital.com/p/company-name); views tracked and trigger a follow-up | No | sales | BUILT AND VERIFIED | Unguessable, non-indexed address; views counted without bots; the owner is told at the first view. | — | — |
| REQ-114 | §Sales | Queue page: every site waiting with source and stage (Pulling Semrush, AI reviewing, Finding contact, Writing proposal, Scheduled) | No | sales | BUILT, AWAITING REAL SERVICE | All stages are used, with the reason when blocked. | Real answers. | Semrush, Anthropic key |
| REQ-115 | §Sales | Daily send limit setting 40–50, default 45; 7 days a week (weekends switchable); 7:30am–9pm | No | sales | BUILT AND VERIFIED | Limit, weekend switch and hours. | — | — |
| REQ-116 | §Sales | Random 3–30 minute gaps; today's schedule shows each send time and whether sent | No | sales | BUILT AND VERIFIED | Random 3 to 30 minute gaps; today’s times and results shown. | — | — |
| REQ-117 | §Sales | Sender details + unsubscribe in every email (Spam Act, CAN-SPAM); unsubscribes never contacted | No | sales | BUILT AND VERIFIED | Footer and one-click unsubscribe. Live sending is refused until a postal address is set. | — | — |
| REQ-118 | §Sales | Upload CSV/Excel: auto column match, duplicates removed, rows join queue under a sales type | No | sales | BUILT AND VERIFIED | Preview, column match, duplicates and bad rows skipped. | — | — |
| REQ-119 | §Sales | Lead finder: niche + area, 20–50, sales type; Google Places; keep strongest by traffic and reviews; find emails/forms; proposals; queue sends with no manual steps | No | sales | PARTIAL | Finds businesses, chooses the strongest by reviews and Semrush traffic, finds contacts, and prepares proposal pages if asked. A person starts the sending. | Sending without any person. One supplied brief asks for it, another forbids it. No real search was made. | Your decision, Google Places, Semrush |
| REQ-120 | §Sales | Archived clients get Follow up and Semrush proposal buttons, logged as Archived client | No | clients | BUILT AND VERIFIED | Archived clients have both actions. The follow-up waits in the outbox. | — | — |
| REQ-121 | §Sales | Upwork: proposal agent feeds Upwork leads with drafts from past projects; can include proposal page link | Partial | upwork | BUILT, AWAITING REAL SERVICE | Existing drafts from samples, unchanged. | No proposal page link by itself: the portal removes own web addresses from Upwork texts on purpose. | Upwork |
| REQ-122 | §Sales | Upwork submission through API only if the key allows; otherwise one click on Upwork | Partial | upwork | BUILT, AWAITING REAL SERVICE | Existing confirmed submission, unchanged. | Not exercised, by instruction. | Upwork scope |
| REQ-123 | Prototype V.shome (line 357) | Sales overview home: sent today vs limit, replies, meetings, queue; funnel; waiting on you | No | sales | BUILT AND VERIFIED | Sent today against the limit, queue, replies, meetings, funnel and waiting work on the sales home. | — | — |
| REQ-124 | §Sales — Inbound and PR | Inbound and PR: 4 blog posts + 2 LinkedIn articles a month and one PR story a quarter, written in the editor (no special build) | n/a | — | NOT APPLICABLE | A work routine; the editor supports it. | — | — |

### Inbox & outbox

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-125 | §Inbox, triage and client email approval | Every incoming message (Upwork, email, WhatsApp, portal) read by AI, labelled, routed, assigned before anyone opens it | No | inbox | PARTIAL | Portal, Gmail, WhatsApp and hand-added messages are labelled, routed and assigned. | Reading and sending Upwork messages. The project’s own Upwork rules exclude them. | Your decision; real accounts |
| REQ-126 | §Inbox, triage and client email approval | Poll Upwork rooms every 5 minutes, Gmail continuously; WhatsApp by webhook | No | inbox | PARTIAL | Gmail is read every minute and WhatsApp arrives by webhook. | Reading and sending Upwork messages. The project’s own Upwork rules exclude them. | Your decision; real accounts |
| REQ-127 | §Inbox, triage and client email approval | Message shows sender + address/channel, AI category, routed to, assignee and why, waiting time | No | inbox | BUILT AND VERIFIED | Sender, channel, category, assignee, reason and time. | — | — |
| REQ-128 | §Inbox, triage and client email approval | Categories: New request, Revision, Approval, Approval + revision, Question, Billing, Complaint, Lead reply, No action | No | inbox | BUILT AND VERIFIED | All categories; “No action” is “Other”. | — | — |
| REQ-129 | §Inbox, triage and client email approval | Routing: new request → task; revision → reopen piece; approval → approved; billing → Robert; complaint → TL + Robert; lead reply → Replied | No | inbox | BUILT AND VERIFIED | Requests become tasks; billing, complaints and lead replies are routed. For approvals and revisions the portal suggests the piece and the step, and the Team Leader confirms, changes, asks back or dismisses it. You decided this. Every decision is recorded. | — | — |
| REQ-130 | §Inbox, triage and client email approval | Assign to client's team leader; leads → Sales; billing → Robert; anyone can reassign | No | inbox | BUILT AND VERIFIED | As described, with reassignment. | — | — |
| REQ-131 | §Inbox, triage and client email approval | Admins filter by person; team leaders and sales see only their own | No | inbox | BUILT AND VERIFIED | As described. | — | — |
| REQ-132 | §Inbox, triage and client email approval | AI drafts a reply for each message; editable; attach files | No | inbox | BUILT, AWAITING REAL SERVICE | AI draft, editable, with new files or client documents. | Real AI output. | Anthropic key |
| REQ-133 | §Inbox, triage and client email approval | Reply to a client from anyone other than its TL goes into the outbox | No | inbox | BUILT AND VERIFIED | Every reply to a client goes to the outbox, including the Team Leader’s own. | — | — |
| REQ-134 | §Inbox, triage and client email approval | Outbox holds every email to a client waiting for its TL (replies, deliveries, keyword reports, Robert's updates, automatic emails) | No | inbox | BUILT AND VERIFIED | Replies, deliveries, reports, invoice reminders, review requests, follow-ups and access reminders. | — | — |
| REQ-135 | §Inbox, triage and client email approval | Outbox item: recipient, subject, drafter, editable text, attachments; Approve and send, Add file, Hold | No | inbox | BUILT AND VERIFIED | All fields and actions. | — | — |
| REQ-136 | §Inbox, triage and client email approval | Outbox shown on TL home and at top of inbox | No | inbox | BUILT AND VERIFIED | Count on the Team Leader home page and a tab in the inbox. | — | — |

### Action plans

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-137 | §Action plans and keyword reports | One row per task; rows combine content items and other tasks across all clients or one | Partial | plan | BUILT AND VERIFIED | Pieces, planned entries and tasks in one list. | — | — |
| REQ-138 | §Action plans and keyword reports | Date tabs with counts: Overdue, Today, This week, This month, Next month, Later, All | No | plan | BUILT AND VERIFIED | Seven tabs with counts. | — | — |
| REQ-139 | §Action plans and keyword reports | Columns: due (Overdue/Due soon flags), client, task, type, owner, status; Open, Assign, Plan content | Partial | plan | BUILT AND VERIFIED | All columns and flags; links to the piece or client. | — | — |
| REQ-140 | §Action plans and keyword reports | Orange row 'Task to assign more client content' when an active client has nothing due next month; Plan content opens calendar | No | plan | BUILT AND VERIFIED | Reminder row for active clients with an allowance and nothing planned. | — | — |
| REQ-141 | §Action plans and keyword reports | One client selected: words delivered vs expected this month and satisfaction score with breakdown | No | plan | BUILT AND VERIFIED | Words against allowance, satisfaction and its parts. | — | — |
| REQ-142 | §Action plans and keyword reports | Auto-logged items: delivered/published, audit fixes, ranking moves top 3/10, drops 5+, traffic change >20% WoW | No | plan | PARTIAL | Published pieces, ranking moves and visits changing by more than 20% in a week appear by themselves. | Audit fixes by themselves. No source for a site audit is named. They can be entered as tasks. | Your decision: which audit tool |
| REQ-143 | §Action plans and keyword reports | Client view: words vs expected (number + bar), Coming up next (4), one table per month for 3 months | No | plan | BUILT AND VERIFIED | Words, next four items and three months. | — | — |
| REQ-144 | §Action plans and keyword reports | Keyword tracking and report cadence by retainer size (thresholds in settings); AI written, TL checked, via outbox | No | report | BUILT, AWAITING REAL SERVICE | Daily position checks and report wording by Claude, by retainer size, through the outbox. | Real answers. | Semrush, Anthropic key |

### Clients

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-145 | §Clients | Filter by status (New first 60 days, Active, Paused, Archived) and billing (Retainer, Pay per piece) | Partial | clients | BUILT AND VERIFIED | New, Active, Paused, Archived; Retainer or Pay per piece. | — | — |
| REQ-146 | §Clients | Columns: client/website/country/billing; status/source; months with us; pieces & words (or vs allowance); billed so far AUD (admin only); satisfaction; team leader | Partial | clients | BUILT AND VERIFIED | All columns; money only for permitted people. | — | — |
| REQ-147 | §Clients | Totals: pay-per-piece billed this month, retainers this month (AUD), avg satisfaction, archived to re-engage | No | clients | BUILT AND VERIFIED | All four totals. | — | — |
| REQ-148 | §Clients | Admins add client sources | No | clients | BUILT AND VERIFIED | Admins edit sales types, which are the sources. | — | — |
| REQ-149 | §Clients | Archived clients: Follow up (AI email from marketing@) and Semrush proposal | No | clients | BUILT AND VERIFIED | Both actions; the email is AI-written when Claude is connected. | — | — |
| REQ-150 | §Clients | Profile: name, website and other domains, country, industry, contacts, source, dates, TL, lead writer, delivery method, show writer names | Partial | clients | BUILT AND VERIFIED | All fields, including other domains. | — | — |
| REQ-151 | §Clients | Commercials (admin only): billing model, price per piece/word/retainer, invoice currency, margin (default 35%) | No | clients | BUILT AND VERIFIED | All fields, Admin only. | — | — |
| REQ-152 | §Clients | Writer offer for TLs: rate worked out from price and margin, per word or per piece | No | clients | BUILT AND VERIFIED | Per word and per piece, without price or margin. | — | — |
| REQ-153 | §Clients | Connections: GA4, Search Console, Semrush project, Google Sheet tracker, WordPress, Upwork contract, Xero contact, WhatsApp | Partial | clients | PARTIAL | Google Analytics, Search Console, Business Profile, Sheet, WordPress, Xero contact and WhatsApp are used by their connections. Semrush needs no setting per client. | The Upwork contract is only noted. See REQ-073. | Your decision; real accounts |
| REQ-154 | §Clients | Satisfaction score 0–100: NPS, AI message tone 30 days, on-time, traffic trend; weights in settings; breakdown on client, action plan, reviews | No | report | BUILT, AWAITING REAL SERVICE | Score with weights and named missing parts, using message tone and imported traffic. | Tone from the real Claude. | Anthropic key |
| REQ-155 | §Clients — Client login | Client login — Ask Bough: plain-English questions answered from that client's data only, with links to source records | No | portal | BUILT, AWAITING REAL SERVICE | Answers only from the client’s records, with links; a plain summary without Claude. | Real answers not tested. | Anthropic key |
| REQ-156 | §Clients — Client login | Client login — Requests: form + email + WhatsApp into the TL's inbox | No | portal | BUILT, AWAITING REAL SERVICE | Form, email and WhatsApp reach the Team Leader’s inbox. | Live email and WhatsApp. | Google, Meta |

### Delivery

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-157 | Scope: Delivery; prototype V.calendar (line 467) | Editorial calendar per client: type tabs with counts, research base, Rebuild calendar, See gap analysis, columns Due/Title/Type/Status/Writer/Brief/Draft/Editor/Performance | Partial | delivery | BUILT AND VERIFIED | Type tabs with counts, keyword basis, plan for next month with a preview, gap analysis, brief, draft and performance. | — | — |
| REQ-158 | Scope: Delivery; prototype genbrief (line 694) | Briefs generated by AI into Google Docs | No | delivery | BUILT, AWAITING REAL SERVICE | Briefs are written in the portal with AI suggestions and can be made into a Google Doc. | A live account. | Google Workspace account, Anthropic key |
| REQ-159 | prototype genart (line 695) | Drafts generated by AI | No | delivery | BUILT, AWAITING REAL SERVICE | AI first draft shown for copying, never placed automatically. | Real output not tested. | Anthropic key |
| REQ-160 | Scope: Delivery; prototype V.editor (lines 483-502) | Article editor: list with search/Up next/Finished, live document autosave, Brief/Outline/Prompts/Comments tabs, word count ±5% and keyword panel | Partial | delivery | BUILT AND VERIFIED | Autosave, outline, prompts, keywords, comments, scores, history, ±5% word count. | — | — |
| REQ-161 | prototype atab prompts + selfcheck (lines 497, 701) | Writer runs 'AI editor self-check' (Verified prompt) before submitting | No | delivery | BUILT, AWAITING REAL SERVICE | Self-check on demand. | Real output not tested. | Anthropic key |
| REQ-162 | Scope: Delivery; data model 'scores'; prototype score (line 702) | AI and team leader scoring: 5 categories ×20 (Structure, Grammar, E-E-A-T, Uniqueness, Brief), tier, TL score counts | Partial | delivery | BUILT AND VERIFIED | Five categories of 20 and a tier. Only the Team Leader score opens the client step. | AI score tested with fake answers. | — |
| REQ-163 | Scope: Delivery; prototype flow (line 214) | Status flow: Not started → Brief ready → Writing → Submitted → AI check → TL edit → Client review → Revisions → Approved → Delivered → Published | Partial | delivery | BUILT AND VERIFIED | All eleven stages, enforced on the server. | — | — |
| REQ-164 | Scope: Delivery; prototype capprove/creject (lines 475, 674) | Client approval: Approve / Request changes | No | delivery | BUILT AND VERIFIED | Approve or ask for changes with a note. | — | — |
| REQ-165 | Scope: Delivery; prototype V.vaq (line 622) | VA upload queue: approved pieces, doc link, live URL, Mark live | No | delivery | BUILT AND VERIFIED | Queue, address and Mark live. | — | — |
| REQ-166 | Scope: People; prototype assignPanel (line 478) | Writer matching in Assign panel (account writer first, then ratings, then score) | No | delivery | BUILT AND VERIFIED | Account writer, ratings, then score. | — | — |
| REQ-167 | prototype V.types (line 613) | Content type processes: brief includes, steps, delivered as, quality check; admins add types without code | Partial | delivery | BUILT AND VERIFIED | Admins add, rename, describe and hide content types under Settings. Writers see the process next to each piece. | — | — |
| REQ-168 | prototype editor (line 492), deliver (line 703) | Deliver to: Google Doc, Word, Upwork message, Google Sheet, Email, VA upload; Approve and deliver | No | delivery | PARTIAL | Google Doc, Word, Sheet, email, WordPress draft and VA upload. | Upwork message. See REQ-073. | Your decision; real accounts |
| REQ-169 | prototype V.thome (line 363) | Team leader home: sent to you 24h, needs your approval, client emails waiting, notifications, clients this month, writers this week | No | delivery | BUILT AND VERIFIED | Waiting work, client emails, clients this month and writers this week. | — | — |

### Operations

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-170 | Scope: Operations; data model documents; prototype V.documents (line 609) | Documents: 'What we need' checklist per client, Verified/Not verified types, Generate with AI, Add document type (unverified until admin signs off) | Partial | clients | BUILT, AWAITING REAL SERVICE | Checklist, approval of types, and drafts by Claude that a person reads and saves. | Real AI output. | Anthropic key |
| REQ-171 | Scope: Operations; data model access_details; prototype (line 611) | Access details: Granted/Requested/Not needed, encrypted logins visible to admins only, Chase | No | clients | BUILT AND VERIFIED | Encrypted, revealed only by Admins and logged. Requested access can be chased. | — | — |

### People

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-172 | Scope: People; prototype wProfile (line 510) | Writer profiles: contact, location, TL, best niches/types, hours, on-time, score + tier, favourite drink, score by category | Partial | people | BUILT AND VERIFIED | All fields and scores per category. | — | — |
| REQ-173 | prototype V.writers (line 527) | Writers list + Find the best writer (niche × content type) | No | people | BUILT AND VERIFIED | Search by topic and content type on the writers page. | — | — |
| REQ-174 | Scope: People; data model writer_preferences; prototype V.onboarding (line 522) | Onboarding: steps checklist and preferences form (6 groups rated 1–10 + favourite drink) | No | people | BUILT AND VERIFIED | Seven steps and the rating form. | — | — |
| REQ-175 | Scope: People; prototype V.myfeedback (line 513) | Feedback: AI vs TL scores, month on month, piece performance, feedback timeline | No | people | BUILT AND VERIFIED | Both scores, months, categories and notes. | — | — |
| REQ-176 | Scope: People; data model training_modules/quiz_results; prototype V.training (line 616) | Training: modules (slides, video, article), verified/draft, progress, quiz (80% pass), create module with AI | No | people | BUILT AND VERIFIED | Modules, slides, video link, quiz at 80%, AI drafts. | AI drafts tested with fake answers. | — |
| REQ-177 | Scope: People; data model policies/policy_reads; prototype (line 619) | Policies, procedures and company documents: upload, version, audience, mark as read, read-by counts | No | people | BUILT AND VERIFIED | Text or file, versions, audience, confirmation and counts. | — | — |
| REQ-178 | Scope: People; data model news_items/accepted_sources; prototype V.updates (line 633) | Updates: daily pull from accepted sources, AI summary, tags, topic/source filters, manage accepted sources | No | people | BUILT, AWAITING REAL SERVICE | Daily pull from accepted sources with summary and tags; sources that fail say why. | A real source and real AI output. | Anthropic key |
| REQ-179 | prototype V.mywork (line 505) | Writer home (My work): pipeline, KPIs, notifications | Partial | people | BUILT AND VERIFIED | Pipeline, waiting work, figures and notifications. | — | — |

### Money

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-180 | Scope: Money; data model invoices | Client invoices in Xero, multi-currency, reported in AUD | No | money | BUILT, AWAITING REAL SERVICE | Multi-currency invoices with AUD totals, sent to Xero as drafts. | A test organisation in Xero. | Xero app |
| REQ-181 | prototype ACC.clients (line 571) | Accounting → Client invoices: KPIs in AUD, list, view, PDF/Word download, remind, mark paid, checks, next-month drafts, FX table | No | money | BUILT AND VERIFIED | KPIs, list, view, PDF through print, Word, reminders, paid, void, drafts for retainers and pieces, exchange rates. | — | — |
| REQ-182 | Scope: Money; data model writer_invoices; prototype ACC.writers (line 584), V.mypay (line 592) | Writer invoices: calculated from approved work (word cap at brief target), writer upload, difference, approve matched for payment run | No | money | BUILT AND VERIFIED | Pay capped at the brief target; a difference needs a note. The payment run stays outside. | — | — |
| REQ-183 | Scope: Money; prototype ACC.revenue (line 589) | Revenue: by month AUD ex GST, totals, growth, top client, revenue per writer | No | money | BUILT AND VERIFIED | By month, total, growth against the same part of last year, top clients and revenue per writer. | — | — |

### Reporting

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-184 | Scope: Reporting; data model metrics_daily, keywords | Client dashboards from GA4, Search Console and Semrush | No | report | BUILT, AWAITING REAL SERVICE | Dashboards from daily Google and Semrush figures, or from imported files. | Live figures. | Google, Semrush |
| REQ-185 | prototype V.dash + D.* (lines 541-565) | Dashboard tabs: Overview, Content performance, Intent and brand, Positions, URL leaderboard, Gap analysis, Quick wins, Keyword tracker (+ Client reviews for admins) | No | report | BUILT AND VERIFIED | All tabs, including gap analysis. | — | — |
| REQ-186 | prototype D.overview (line 547) | Content ROI: content cost vs return (enquiries × client-set value), payback month | No | report | BUILT AND VERIFIED | Cost, return, ratio and payback month from issued invoices, imported enquiries and the value per enquiry. Only for people who see prices. | — | — |
| REQ-187 | Scope: Reporting; data model surveys/reviews; prototype V.reviews (line 596), V.survey (line 604) | Reviews and surveys: Google reviews, NPS survey every 6 months, review ask once per 6 months with no screening, rank by NPS/stars/satisfaction | No | report | BUILT, AWAITING REAL SERVICE | Survey every 6 months, review request once per 6 months without screening, reviews from Google or entered by hand. | Live reviews. | Google Business Profile approval |

### Settings

| ID | Brief section | Requirement | Before | Module | Status | Now | Still missing | Depends on |
|---|---|---|---|---|---|---|---|---|
| REQ-188 | prototype V.settings (line 644) | Settings: integrations status, roles overview, defaults (margin, word cap, outbound limit, review/survey cadence) | Partial | platform | BUILT AND VERIFIED | Margin, word tolerance, pass mark, survey and report figures under Admin → Settings; outbound limit under Sales. | — | — |
