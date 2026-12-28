# Role completion matrix

State on 27 December 2026. Working folder on top of commit `82649dc`; nothing is committed. IDs refer to the [completion tracker](2027-completion-tracker.md) and the [feature matrix](feature-completion-matrix.md).

## Completion by role

A requirement can count for more than one role, so the rows do not add up.

| Role | Counted | Complete before | Complete now | Live check pending | Other | Permissions |
|---|---|---|---|---|---|---|
| Super Admin | 28 | 20 (71%) | **20 (71%)** | 7 | 1 | All |
| Admin | 38 | 30 (79%) | **30 (79%)** | 8 | — | 108 |
| Sales | 27 | 16 (59%) | **16 (59%)** | 10 | 1 | 20 |
| Team Leader | 35 | 23 (66%) | **24 (69%)** | 11 | — | 60 |
| Writer | 15 | 10 (67%) | **10 (67%)** | 5 | — | 26 |
| VA | 8 | 6 (75%) | **6 (75%)** | 2 | — | 24 |
| Client | 18 | 10 (56%) | **10 (56%)** | 8 | — | 13 |

Permissions are read from the development database: 251 rows. The 250 rows from before are unchanged. One was added in this phase: clients may upload documents (`portal.documents.upload`), and only for a client where the agency switched uploads on. The old role Employee has no permissions and is kept for existing records only.

## Super Admin

| | |
|---|---|
| **Lands on** | `/admin/dashboard` |
| **Menu** | Platform menu: Sales, Operations (Inbox, Action plans) and Money (Accounting, Client invoices, Writer invoices), all with one workspace picker, then workspaces, users, connections, operations, MCP, Upwork, roles, activity, system. Inside a workspace the Admin menu. |
| **May do** | Everything, except approving something for a client. Only this role manages roles, prompts, connections and Upwork, and approves policies and writer payments. |
| **Reaches** | All workspaces and clients |
| **Never reaches** | Approval for a client, which belongs to the client's own Team Leader |
| **Differs from the brief or prototype** | The agency overview is a page of the workspace, not the landing page. AGENTS.md sets this. |

- **Live check pending:** REQ-025, REQ-042, REQ-043, REQ-073, REQ-099, REQ-121, REQ-122
- **Partial, your decision or an outside file:** REQ-126

## Admin

| | |
|---|---|
| **Lands on** | `/{workspace}/dashboard`: agency overview |
| **Menu** | Overview. **Sales:** Sales overview, Lead database, Proposal queue, Find new leads. **Operations:** Inbox, Action plans, Tasks. **Delivery:** Clients, Editorial calendar, Article editor, Documents, Content types, Link prospects, Upload queue. **Performance:** Performance, Accounting, Reviews and surveys. **Team:** Writers, Team, Training, Updates. **Settings:** Settings, Activity. |
| **May do** | All workspace, delivery, sales, money, people and reporting actions |
| **Reaches** | Every client of the workspace, without separate access |
| **Never reaches** | Other workspaces, `/admin`, Upwork, any approval for a client, and payment approval unless a Super Admin grants it to the role |
| **Differs from the brief or prototype** | Settings shows services, roles, defaults and prompts, but only a Super Admin changes them. |

- **Live check pending:** REQ-099, REQ-142, REQ-149, REQ-170, REQ-176, REQ-178, REQ-186, REQ-187
- **Partial, your decision or an outside file:** none

## Sales

| | |
|---|---|
| **Lands on** | Sales overview |
| **Menu** | **Sales:** Sales overview, Lead database, Proposal queue, Find new leads. **Operations:** Inbox. **Team:** Training, Updates. |
| **May do** | Leads, proposals, lead finder, send schedule, own messages |
| **Reaches** | Leads of the workspace, own messages |
| **Never reaches** | Client records, delivery, prices, writer pay, accounting, Upwork, MCP |
| **Differs from the brief or prototype** | The brief gives Upwork to Sales. The project rule keeps it with Super Admins. |

- **Live check pending:** REQ-093, REQ-109, REQ-110, REQ-111, REQ-112, REQ-114, REQ-119, NEW-SALES-02, NEW-SALES-03, NEW-SALES-04
- **Partial, your decision or an outside file:** REQ-108

## Team Leader

| | |
|---|---|
| **Lands on** | `/{workspace}/dashboard`: My team, with the work that waits |
| **Menu** | My team. **Operations:** Inbox, Action plans, Tasks. **Delivery:** Clients, Editorial calendar, Article editor, Documents, Content types, Link prospects, Upload queue. **Performance:** Performance, Reviews and surveys. **Team:** Writers, Training, Updates. **Settings:** Settings. (Team and Activity appear only with their permission, which only Admins have.) |
| **May do** | Runs delivery and scores pieces. **The only role that can release something to a client**, and only for clients they lead. |
| **Reaches** | Clients they have access to |
| **Never reaches** | Prices, margin, Xero, other leaders' clients, the sales pipeline unless switched on, accounting |
| **Differs from the brief or prototype** | None |

- **Live check pending:** REQ-088, REQ-142, REQ-158, REQ-159, REQ-162, REQ-168, REQ-170, REQ-187, NEW-DEL-01, NEW-DEL-02, NEW-DEL-04
- **Partial, your decision or an outside file:** none

## Writer

| | |
|---|---|
| **Lands on** | My work |
| **Menu** | **My work:** My work, Article editor, My feedback, My pay. **Operations:** Tasks. **Delivery:** Clients, Documents, Link prospects. **Team:** Onboarding, Training, Updates. **Settings:** Settings. |
| **May do** | Writes and submits own pieces, comments, own scores and pay |
| **Reaches** | Own pieces of clients they have access to |
| **Never reaches** | Prices, client contacts and WhatsApp number, staff lists, other writers' pay, scoring, approval, publishing |
| **Differs from the brief or prototype** | None |

- **Live check pending:** REQ-161, REQ-175, REQ-176, REQ-178, NEW-DEL-05
- **Partial, your decision or an outside file:** none

## VA

| | |
|---|---|
| **Lands on** | Upload queue |
| **Menu** | **Delivery:** Upload queue, Tasks, Documents, Clients, Article editor, Link prospects. **Team:** Training, Updates. **Settings:** Settings. |
| **May do** | Upload queue, recording the live address, tasks, documents |
| **Reaches** | Work of clients they have access to |
| **Never reaches** | Prices, inbox, accounting, writers, reporting, scoring, approval |
| **Differs from the brief or prototype** | None |

- **Live check pending:** REQ-176, REQ-178
- **Partial, your decision or an outside file:** none

## Client

| | |
|---|---|
| **Lands on** | `/{workspace}/dashboard`: client portal home |
| **Menu** | Dashboard. **Content:** Content plan, Action plan. **Support:** Requests, Ask Bough. **Results:** Reports, Survey. |
| **May do** | Reads own pages, approves or asks for changes, sends requests, answers surveys, follows keywords, fills in the questionnaire, and uploads files where the agency switched that on |
| **Reaches** | Clients they were given |
| **Never reaches** | Scores, costs, margins, internal notes, answers that staff wrote in the questionnaire, drafts, anything not released, all staff pages, MCP |
| **Differs from the brief or prototype** | Return on content is not shown (REQ-186) |

- **Live check pending:** REQ-043, REQ-144, REQ-155, REQ-156, REQ-184, REQ-186, REQ-187, NEW-DEL-05
- **Partial, your decision or an outside file:** none

## Checked rules

| Rule | Result | Evidence |
|---|---|---|
| Nothing goes to a client without their own active Team Leader | PASS | Email: outbox and a database trigger. Pieces: `DeliveryWorkflowService`. Surveys, documents, reports and tasks: `ClientReleaseService`. Admin and Super Admin are refused in tests and in the browser. Without an active Team Leader the item is held, with the reason |
| A client's own approval in the portal counts at once | PASS | `ClientPortalTest`, browser story |
| Emails and WhatsApp messages never approve or reopen a piece | PASS | `MessageDecisionTest`, browser |
| Upwork is for Super Admins only | PASS | `UpworkSecurityTest`: every route refuses all other roles |
| A workspace Admin is optional, and reaches all its clients | PASS | `WorkspaceAdminAccessTest` |
| Every workspace role can select its workspace | PASS | `WorkspaceSelectionTest` |
| No role sees another workspace | PASS | `WorkspaceIsolationTest`, `RowLevelSecurityTest`, `HostileRequestsTest`, browser story |
| A Writer sees no staff-only quality notice | PASS | `WriterQualityFinalTest`, browser |
| Every menu link opens for its role | PASS | Browser, all seven roles |
