# Implementation gap analysis

State on 27 December 2026. Working folder on top of commit `82649dc`; nothing is committed. It replaces the version of 26 December.

Details: [completion tracker](2027-completion-tracker.md), [feature matrix](feature-completion-matrix.md), [role matrix](role-completion-matrix.md), [roadmap](remaining-development-roadmap.md), [external blockers](external-blocker-checklist.md).

## Result in short

- **No approved requirement is left that can be finished with code alone.** 166 of 248 requirements are complete. Another 76 are finished in code and wait for a real account, server or file.
- **6 requirements are neither:** REQ-012, REQ-108, REQ-125, REQ-126, OLD-10, OLD-11. The reasons are below.
- **No outside service was used with a real account.** That is the largest risk left. Expect corrections when Claude, Google, Semrush, Xero, WhatsApp and Upwork are first connected.
- **The portal is not ready for production yet.** It needs a server, a staging run and an outside security test. See [production readiness](production-readiness.md).

## Figures

| | Complete before | Complete now | Live check pending | Complete or pending | Partial | Your decision | Outside file | Not counted |
|---|---|---|---|---|---|---|---|---|
| 2027 brief | 126 of 182 (69%) | **127 of 182 (70%)** | 51 | 98% | 2 | 1 | 1 | 6 |
| With the extra requirements | 150 of 215 (70%) | **151 of 215 (70%)** | 60 | 98% | 2 | 1 | 1 | 6 |
| Older briefs | 7 of 35 (20%) | **15 of 33 (45%)** | 16 | 94% | 1 | 1 | 0 | 2 |
| **Everything** | 157 of 250 (63%) | **166 of 248 (67%)** | 76 | 98% | 3 | 2 | 1 | 8 |

- "Complete before" is the state of 26 December 2026.
- The same AI tool wrote the code, tested it and judged it. That is not an independent check.
- The percentage of complete requirements stays below 100% on purpose: no outside service was used with a real account.
- 11 complete requirements have automated tests but no browser step: REQ-013, REQ-016, REQ-017, REQ-117, REQ-120, REQ-062, NEW-CLI-04, NEW-CLI-05, OLD-06, OLD-12, OLD-28. For another 79 only the page was opened, not each function clicked.

| Status | Meaning |
|---|---|
| COMPLETE AND VERIFIED | Every part that was asked for is there and tested. What was clicked in a browser is in its own column |
| CODE COMPLETE — LIVE VERIFICATION PENDING | Finished and tested with invented answers. It has never run with the real account, server or file |
| PARTIAL | A part is missing. The reason is given |
| BLOCKED BY EXTERNAL DEPENDENCY | Cannot be finished without something from outside |
| AWAITING BUSINESS DECISION | Bough Digital has to choose first |
| SUPERSEDED, NOT APPLICABLE | Replaced by a later decision, or outside this portal. Left out of the percentages |

## Neither complete nor waiting for a live check

| ID | Requirement | Status | Why |
|---|---|---|---|
| REQ-012 | Laravel is fine if auth, storage, realtime and queues use hosted services | AWAITING BUSINESS DECISION | Live updates, writing together and background work need a server with running programs. Production now has file hosting only. |
| REQ-108 | Import the 1,560 agency database as Agency outbound with extra fields | BLOCKED BY EXTERNAL DEPENDENCY | The import is built and tested with invented rows. The real file was never supplied. |
| REQ-125 | Every incoming message is read by AI, labelled, routed and assigned | PARTIAL | Messages in the portal, by email and by WhatsApp are read, labelled and routed. Upwork messages are not sorted by Claude: Upwork’s rules limit storing its data to 24 hours, and Upwork is for Super Admins only, while the inbox belongs to the workspace. |
| REQ-126 | Upwork rooms every 5 min, Gmail continuous, WhatsApp webhook | PARTIAL | Gmail and WhatsApp are built. Upwork rooms can be read every hour once Upwork allows it and the server setting is on. Every 5 minutes would use 288 of 500 calls a day. |
| OLD-10 | About 40 further MCP tools: calendar, articles, scoring, writers, Semrush, outreach, prompts, reports, task create/update, time | PARTIAL | 37 tools are built. The others are left out on purpose, with the reason for each in docs/mcp.md. OAuth needs Laravel Passport, which is your decision. |
| OLD-11 | Outreach campaigns of 18 types, for Bough or for a client (link building, PR, guest posts), each with contacts, limit, window, status, launch/pause | AWAITING BUSINESS DECISION | Outreach campaigns for clients. The 2027 brief describes sales outreach for Bough Digital only and does not mention campaigns for clients. |

Left out of the count:

| ID | Requirement | Status | Evidence |
|---|---|---|---|
| REQ-002 | Working core in 4 weeks, go-live in about 14 weeks | NOT APPLICABLE | - |
| REQ-005 | App: Next.js, Tailwind and shadcn/ui | NOT APPLICABLE | - |
| REQ-006 | Database, auth, files and realtime: Supabase | NOT APPLICABLE | - |
| REQ-010 | Hosting: Vercel and Supabase cloud | NOT APPLICABLE | - |
| REQ-028 | Sales: leads, queue, finder, schedule, sales replies; no commercials, pay, accounting or delivery | SUPERSEDED | Your later decision: Upwork stays with Super Admins. |
| REQ-082 | Start integration approvals in week 1 | NOT APPLICABLE | A schedule task for people, not software. |
| OLD-14 | Several sending accounts (SMTP or Gmail) with own daily limit, signature, test and health | SUPERSEDED | The 2027 brief says that all sales email goes through one shared mailbox. |
| OLD-23 | Publish approved posts automatically through Meta, X and LinkedIn, with Canva designs, schedule per platform and results | NOT APPLICABLE | Social media automation is a separate quotation (brief 20) and not part of this portal. |

## By module

| Module | Counted | Complete before | Complete now | Live check pending | Other |
|---|---|---|---|---|---|
| Core infrastructure | 17 | 8 (47%) | **8 (47%)** | 8 | 1 |
| Authentication and user management | 6 | 3 (50%) | **3 (50%)** | 3 | — |
| Multi-workspace management | 4 | 4 (100%) | **4 (100%)** | 0 | — |
| Roles and permissions | 17 | 17 (100%) | **17 (100%)** | 0 | — |
| Sales | 32 | 21 (66%) | **21 (66%)** | 10 | 1 |
| Upwork | 4 | 0 (0%) | **0 (0%)** | 3 | 1 |
| Delivery | 13 | 10 (77%) | **11 (85%)** | 2 | — |
| Editorial calendar | 6 | 2 (33%) | **2 (33%)** | 4 | — |
| Brief generation | 2 | 1 (50%) | **1 (50%)** | 1 | — |
| Article editor | 4 | 2 (50%) | **2 (50%)** | 2 | — |
| AI quality scoring | 2 | 1 (50%) | **1 (50%)** | 1 | — |
| Team Leader approval | 4 | 3 (75%) | **3 (75%)** | 1 | — |
| Client approval | 3 | 3 (100%) | **3 (100%)** | 0 | — |
| VA publication | 3 | 2 (67%) | **2 (67%)** | 1 | — |
| Operations | 16 | 13 (81%) | **13 (81%)** | 3 | — |
| Email inbox and approvals | 21 | 15 (71%) | **15 (71%)** | 5 | 1 |
| People and writer management | 6 | 5 (83%) | **5 (83%)** | 1 | — |
| Writer onboarding and preferences | 2 | 2 (100%) | **2 (100%)** | 0 | — |
| Writer matching | 1 | 1 (100%) | **1 (100%)** | 0 | — |
| Training and policies | 7 | 5 (71%) | **5 (71%)** | 2 | — |
| Money and invoicing | 18 | 16 (89%) | **16 (89%)** | 2 | — |
| Xero integration | 2 | 0 (0%) | **0 (0%)** | 2 | — |
| Client portal | 6 | 4 (67%) | **4 (67%)** | 2 | — |
| Reporting and analytics | 9 | 5 (56%) | **5 (56%)** | 4 | — |
| GA4, Search Console and Semrush | 3 | 0 (0%) | **0 (0%)** | 3 | — |
| UI/UX, responsiveness and animations | 7 | 7 (100%) | **7 (100%)** | 0 | — |

## By business workflow

| Workflow | Counted | Complete before | Complete now | Live check pending | Works today without outside accounts |
|---|---|---|---|---|---|
| Content delivery (Semrush to reporting) | 24 | 14 (58%) | **14 (58%)** | 10 | Yes. Keywords come from a file; without Claude, briefs, drafts and scores are written by hand |
| Sales outreach (lead to client) | 20 | 8 (40%) | **8 (40%)** | 11 | Yes, with sending simulated and leads added or imported |
| Upwork (job to proposal) | 4 | 0 (0%) | **0 (0%)** | 3 | No, the connection is needed. Proposals can be copied by hand |
| Client communication (message to approved reply) | 21 | 14 (67%) | **14 (67%)** | 5 | Yes, through the portal or typed in, with email simulated |
| Client invoicing | 8 | 6 (75%) | **6 (75%)** | 2 | Yes, once the business number and bank details are entered |
| Writer pay | 4 | 4 (100%) | **4 (100%)** | 0 | Yes, without the bill in Xero |
| Reporting to clients | 9 | 3 (33%) | **3 (33%)** | 6 | With figures imported from a file |
| Writer onboarding and learning | 8 | 6 (75%) | **6 (75%)** | 2 | Yes, with modules written by hand |

## What this phase added

| Area | New |
|---|---|
| Upwork | Sorting of proposal activity, reading of rooms, results and contracts behind three locks, all off. Automatic checks can only be allowed on the server, and are off |
| Sales | Reusable texts with variables, test email, slow start, addresses and domains that must not be contacted, saved import columns, tiers, a first sentence from the website, results as CSV |
| Semrush | Position tracking, monthly snapshots of client and competitors, competitor pages |
| Clients | Questionnaire, background, folders, client uploads, website audit from a Screaming Frog file, report builder for Word and PDF |
| Content | Review steps you can set per content type, comparison articles, content strategy, social posts, return on content, calendar as an Excel file or sheet, search in rated pieces |
| People | Feedback by quality of recent work, writer of the month, hours by category |
| Links | Websites that may link to a client, and the links obtained |
| Claude access (MCP) | 37 tools, 22 scopes and a list of every call |
| Connections | Every service has a test, its last result, a history and a plain error text |

## Security points

| Point | State |
|---|---|
| `docs/.env` holds what looks like a real database password and key | **Open. Needs your approval**, see [the steps](2027-security-review.md#the-file-docsenv) |
| Row-level security in production | **Open.** On in development, off in production |
| Independent penetration test | NOT RUN |
| All points of the earlier audit | Solved, with tests |
| Points found in this phase | Solved, with tests. See [the security review](2027-security-review.md#found-in-the-final-phase) |

## Known limits

- Google Places gives at most 60 results for a search.
- Semrush is read for at most 500 own keywords. Its answer format for Position Tracking comes from the documentation.
- Semrush allows keeping its data for one month unless it agrees in writing. The portal keeps the history, because reports need it. **Ask Semrush for that permission.**
- Upwork allows storing its data for 24 hours unless it agrees. The portal keeps job texts and proposals longer. **Clear this with Upwork before connecting.**
- WordPress has no standard field for a meta title.
- Old Excel files (`.xls`) are refused; `.xlsx` and CSV work.
- A training video is a set of slides that the browser reads aloud, not a video file.
- LinkedIn posts are pasted in by hand, because LinkedIn forbids automatic reading.
- Opens and clicks of emails are not tracked. Views of proposal pages are.
- A writer is planned with 300 words an hour. That is an assumption.

## Verification

| Check | Result |
|---|---|
| Full test suite, database rules off | PASS, 996 tests, 10,595 assertions |
| Full test suite, database rules on | PASS, 996 tests, 10,595 assertions |
| Browser checks in Chrome | PASS, 433 of 433. See the [browser report](2027-browser-test-report.md) |
| 126 page and role combinations at 8 widths | PASS |
| Firefox, WebKit and imitated phones | PASS, 258 of 258 |
| Code style, frontend build | PASS |
| `composer audit`, `npm audit` | PASS, no known weakness |
| Backup restored into a new database, and the migrations rehearsed on that copy | PASS |
| Development data | PASS, unchanged except one added permission row |
| Outside services, S3, staging, production | NOT RUN |
| Real Safari, real phones, screen reader | NOT RUN |
| Independent penetration test | NOT RUN |
