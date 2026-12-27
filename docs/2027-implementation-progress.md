# Portal 2027: progress and remaining work

> **Older report.** The current state is in the [completion tracker](2027-completion-tracker.md) and the [gap analysis](implementation-gap-analysis.md). Counts below were made before the stricter audit.

Status on 26 December 2026. The full list with evidence is in [2027-requirements-audit.md](2027-requirements-audit.md).

**The connections that were missing are now written. What remains needs an account, a server or a decision.** A connection tested only with invented answers is never counted as verified.

| | Previous report | Now |
|---|---|---|
| Built and verified | 131 | 133 |
| Built, awaiting the real service | 21 | 37 |
| Partly built | 10 | 9 |
| Blocked by something outside | 18 | 1 |
| Awaiting your decision | 1 | 1 |
| Awaiting a server | 1 | 1 |
| Not applicable | 6 | 6 |
| **Total** | **188** | **188** |

REQ-073 moved from “awaiting the real service” to “partly built”. The earlier label hid that Upwork messages are not read at all.

## Decided

| Question | Decision |
|---|---|
| May a client’s message approve or reopen a piece by itself? (REQ-129) | No. Claude suggests, the Team Leader confirms. Clients who press Approve in the portal act at once, as before. |
| Where will the portal run? (REQ-012) | A server with a shell: Ubuntu 24.04, 4 processors, 8 GB, about 160 GB. Not ordered yet. |

## Open questions

| | Question | Options | Recommendation |
|---|---|---|---|
| 1 | **Exchange rates** (REQ-025). The brief says Xero; as far as known, Xero has no address for rates. | A. European Central Bank, every week by itself<br>B. A Super Admin enters them | **A**: set `PORTAL_FX_SOURCE=ecb`. A rate somebody entered is never changed. |
| 2 | **Income and costs by month** (REQ-099): from the portal or from Xero? | A. Portal<br>B. Xero<br>C. Both | **A**. Invoices reach Xero from the portal, so C would count them twice. |
| 3 | **Upwork messages** (REQ-073, 125, 126, 153, 168). The project’s rules allow no messages, only Super Admins may use Upwork, and asking every 5 minutes takes 288 of the 500 calls a day. | A. Leave them in Upwork, add important ones by hand<br>B. A Super Admin reads them in the portal, every 30 minutes<br>C. Team Leaders read them too | **A** now. B once Upwork grants the scope. C would lift the limit to Super Admins. |
| 4 | **Outreach without a person** (REQ-119). One supplied brief asks for “no manual steps”, another says nothing is sent without approval. | A. The portal prepares, a person starts the sending<br>B. Sending is automatic too | **A** until the first 50 or so proposals have been read. |
| 5 | **Audit fixes in action plans** (REQ-142): from which tool? | A. Entered as tasks<br>B. Semrush Site Audit<br>C. Screaming Frog files | **A** now, B if your Semrush plan includes it. |
| 6 | **Team Leader** for the clients that have none | Choose one for each client | Until then, email to them is held. The dashboard shows how many. |

## Partly built (9)

| ID | Requirement | Works today | Still missing | Depends on |
|---|---|---|---|---|
| REQ-001 | One system to win, write, approve, deliver, bill and report on all content work; agency runs without Robert day to day | Sales, delivery, approval, billing and reporting run in one portal. The connections to Google, Xero, WhatsApp and WordPress are written. | Real accounts, and the open points of REQ-073, 099, 119 and 142. | Accounts, decisions |
| REQ-073 | Upwork API: Job feed, proposals, contract rooms, messages. Note: Confirm proposal submission scope | Job search, drafts and confirmed submission, Super Admin only, unchanged. | Reading and sending Upwork messages. The project’s own Upwork rules exclude them. No live call was made. | Your decision, Upwork scope |
| REQ-099 | Income vs costs by month for the year in AUD (income Xero, costs writer invoices and bills) | Income from issued invoices; costs from writer pay and costs entered by month. | Whether the figures must come from Xero. Both together would count twice. | Your decision |
| REQ-119 | Lead finder: niche + area, 20–50, sales type; Google Places; keep strongest by traffic and reviews; find emails/forms; proposals; queue sends with no manual steps | Finds businesses, chooses the strongest by reviews and Semrush traffic, finds contacts, and prepares proposal pages if asked. A person starts the sending. | Sending without any person. One supplied brief asks for it, another forbids it. No real search was made. | Your decision, Google Places, Semrush |
| REQ-125 | Every incoming message (Upwork, email, WhatsApp, portal) read by AI, labelled, routed, assigned before anyone opens it | Portal, Gmail, WhatsApp and hand-added messages are labelled, routed and assigned. | Reading and sending Upwork messages. The project’s own Upwork rules exclude them. | Your decision; real accounts |
| REQ-126 | Poll Upwork rooms every 5 minutes, Gmail continuously; WhatsApp by webhook | Gmail is read every minute and WhatsApp arrives by webhook. | Reading and sending Upwork messages. The project’s own Upwork rules exclude them. | Your decision; real accounts |
| REQ-142 | Auto-logged items: delivered/published, audit fixes, ranking moves top 3/10, drops 5+, traffic change >20% WoW | Published pieces, ranking moves and visits changing by more than 20% in a week appear by themselves. | Audit fixes by themselves. No source for a site audit is named. They can be entered as tasks. | Your decision: which audit tool |
| REQ-153 | Connections: GA4, Search Console, Semrush project, Google Sheet tracker, WordPress, Upwork contract, Xero contact, WhatsApp | Google Analytics, Search Console, Business Profile, Sheet, WordPress, Xero contact and WhatsApp are used by their connections. Semrush needs no setting per client. | The Upwork contract is only noted. See REQ-073. | Your decision; real accounts |
| REQ-168 | Deliver to: Google Doc, Word, Upwork message, Google Sheet, Email, VA upload; Approve and deliver | Google Doc, Word, Sheet, email, WordPress draft and VA upload. | Upwork message. See REQ-073. | Your decision; real accounts |

## Awaiting your decision (1)

| ID | Requirement | Works today | Still missing | Depends on |
|---|---|---|---|---|
| REQ-025 | FX rates pulled from Xero every Monday, stored by week; convert at issue-week rate; rate shown next to AUD figure | Weekly rates are stored and fixed on the invoice at issue. The portal can read the missing week by itself from the European Central Bank; this is off. A Super Admin can always enter rates. | Which source counts. As far as known, Xero has no address for exchange rates. | Your decision |

## Awaiting a server (1)

| ID | Requirement | Works today | Still missing | Depends on |
|---|---|---|---|---|
| REQ-012 | Laravel acceptable if auth, storage, realtime and queues use hosted services | Laravel with Redis, Horizon, Reverb, a collaboration server and S3 support. All run on this computer; S3 only with a stand-in. | A server with a shell. Release, backup and server files are prepared in deploy/. | Hosting |

## Blocked by something outside (1)

| ID | Requirement | Works today | Still missing | Depends on |
|---|---|---|---|---|
| REQ-082 | Start every integration approval in week 1 (Google and Meta verification are slowest) | What each application needs is in external-credentials-checklist.md. | The applications themselves. Only the owner of the accounts can make them. | Account owner |

## Built, but not confirmed with the real service (37)

What to do for each is in [external-credentials-checklist.md](external-credentials-checklist.md).

| ID | Requirement | Works today | Still missing | Depends on |
|---|---|---|---|---|
| REQ-008 | AI: Claude API — Sonnet for volume, Opus for strategy and audits | Claude calls go through one service with a model per prompt. | Tested with fake answers only. | Anthropic key and budget |
| REQ-011 | Email: Gmail API on marketing@boughdigital.com, one shared account | Approved email leaves through the connected Gmail account and stays in its conversation. New mail is read every minute, once each. | A live mailbox. | Google Workspace account |
| REQ-018 | All Google Docs, Sheets and Drive folders created in marketing@boughdigital.com | A brief or draft becomes a Google Doc in the connected account, in a folder for the client. Tracker sheets are read and written. | A live account. | Google Workspace account |
| REQ-042 | Google sign-in for staff | Sign-in for known staff of one domain. It never creates an account. | A live sign-in. | Google client ID, secret, domain |
| REQ-043 | Magic link for clients | One-time links for client accounts, 15 minutes, no hint whether an account exists. | Covered by automated tests; not received as a real email. | Mail delivery |
| REQ-062 | Table metrics_daily: date, url, clicks, impressions, position, sessions, conversions, keywords_ranked | Visits, clicks, impressions, position and enquiries are kept per day and per page, read daily or imported from a file. | Live figures. | GA4 and Search Console access |
| REQ-071 | Claude API: Briefs, drafts, scoring, triage, proposals, reports, Q&A, training modules. Note: Log cost per client | Briefs, drafts, scoring, triage, proposals, follow-ups, training and Ask Bough. Each works without Claude or says why it cannot. | Tested with fake answers only. Keyword reports use fixed text. | Anthropic key and budget |
| REQ-072 | Semrush API: Keyword databases, competitors, gaps, position tracking, prospect data. Note: Budget API units (brief refers to 'open questions' that are not in the document) | Positions, competitors, prospect figures and keyword gaps, with a monthly unit limit. | Real answers. | Semrush key and unit budget |
| REQ-074 | Google Workspace (marketing@): Gmail send/receive, Drive, Docs, Sheets. Note: OAuth verification 2–6 weeks | Gmail, Drive, Docs and Sheets through one connected account. | A live account. | Google Workspace account |
| REQ-075 | GA4 and Search Console: Dashboards, ROI, content performance. Note: Client grants access to Bough account | Figures are read every day for each client with a property set, and corrected later when Google corrects them. | Live figures. | Access from each client |
| REQ-076 | Google Sheets: Two-way sync with client trackers. Note: Per-client sheet ID and column mapping | Sheet and calendar follow each other every 15 minutes, with a column name per client. Nothing is deleted on either side. | A real tracker. | Google Workspace account |
| REQ-077 | Xero API: Client invoices (multi-currency), payment status, writer bills, weekly FX. Note: Bough org only | Issued invoices and approved writer invoices go to Xero as drafts when a person asks. Payments are read back every hour. Rates: see REQ-025. | A test organisation in Xero. | Xero app |
| REQ-078 | WhatsApp Business Cloud API: Client requests in, replies out. Note: Needs Meta business verification | Signed messages arrive by webhook. Replies wait for the Team Leader and leave within the 24 hours WhatsApp allows. | A live number. | Meta business verification |
| REQ-079 | WordPress REST API: Optional direct upload. Note: VA upload stays default | An approved piece can be put on the client’s site as a draft. It never goes live from the portal. VA upload stays the default. | A real site. | Application password per client |
| REQ-080 | Google Places / Maps API: Lead finder. Note: Plus website crawl for contact emails and forms | Search, reading of each website for a contact address or form, no duplicates. Only the place ID is kept from Google. | A real search. | Google Places key |
| REQ-081 | Slack: Team notifications. Note: Existing workspace | Copies to one Slack channel, by personal choice. Tested with fake answers. | A live message. | Slack webhook address |
| REQ-084 | Every hand-off notifies the next person in the portal, optional Slack or email copy | Each hand-off creates a portal notification, with optional copies by email and Slack. | A live email and Slack message. | Mail account, Slack |
| REQ-109 | All sales email through marketing@; one shared thread per lead | One thread per lead. Sending from the marketing mailbox is written. | A live mailbox. | Google Workspace account |
| REQ-110 | AI drafts each reply; edit, attach, send from portal or mark as sent elsewhere | AI draft, editing, files, sending or marking as sent elsewhere. | Real AI output and real email. | Anthropic key, mail account |
| REQ-111 | Proposal page per lead: Semrush data + AI website review (no Screaming Frog crawl) | Page per lead from Semrush figures, a review of the website and the lead’s own figures. Says what was not available. | Real answers from both services. | Semrush, Anthropic key |
| REQ-112 | AI plan: what we found, gaps, quick wins, 90-day plan, Book a call | Findings, gaps, quick wins, 90-day plan and booking link. | AI text tested with fake answers only. | Anthropic key |
| REQ-114 | Queue page: every site waiting with source and stage (Pulling Semrush, AI reviewing, Finding contact, Writing proposal, Scheduled) | All stages are used, with the reason when blocked. | Real answers. | Semrush, Anthropic key |
| REQ-121 | Upwork: proposal agent feeds Upwork leads with drafts from past projects; can include proposal page link | Existing drafts from samples, unchanged. | No proposal page link by itself: the portal removes own web addresses from Upwork texts on purpose. | Upwork |
| REQ-122 | Upwork submission through API only if the key allows; otherwise one click on Upwork | Existing confirmed submission, unchanged. | Not exercised, by instruction. | Upwork scope |
| REQ-132 | AI drafts a reply for each message; editable; attach files | AI draft, editable, with new files or client documents. | Real AI output. | Anthropic key |
| REQ-144 | Keyword tracking and report cadence by retainer size (thresholds in settings); AI written, TL checked, via outbox | Daily position checks and report wording by Claude, by retainer size, through the outbox. | Real answers. | Semrush, Anthropic key |
| REQ-154 | Satisfaction score 0–100: NPS, AI message tone 30 days, on-time, traffic trend; weights in settings; breakdown on client, action plan, reviews | Score with weights and named missing parts, using message tone and imported traffic. | Tone from the real Claude. | Anthropic key |
| REQ-155 | Client login — Ask Bough: plain-English questions answered from that client's data only, with links to source records | Answers only from the client’s records, with links; a plain summary without Claude. | Real answers not tested. | Anthropic key |
| REQ-156 | Client login — Requests: form + email + WhatsApp into the TL's inbox | Form, email and WhatsApp reach the Team Leader’s inbox. | Live email and WhatsApp. | Google, Meta |
| REQ-158 | Briefs generated by AI into Google Docs | Briefs are written in the portal with AI suggestions and can be made into a Google Doc. | A live account. | Google Workspace account, Anthropic key |
| REQ-159 | Drafts generated by AI | AI first draft shown for copying, never placed automatically. | Real output not tested. | Anthropic key |
| REQ-161 | Writer runs 'AI editor self-check' (Verified prompt) before submitting | Self-check on demand. | Real output not tested. | Anthropic key |
| REQ-170 | Documents: 'What we need' checklist per client, Verified/Not verified types, Generate with AI, Add document type (unverified until admin signs off) | Checklist, approval of types, and drafts by Claude that a person reads and saves. | Real AI output. | Anthropic key |
| REQ-178 | Updates: daily pull from accepted sources, AI summary, tags, topic/source filters, manage accepted sources | Daily pull from accepted sources with summary and tags; sources that fail say why. | A real source and real AI output. | Anthropic key |
| REQ-180 | Client invoices in Xero, multi-currency, reported in AUD | Multi-currency invoices with AUD totals, sent to Xero as drafts. | A test organisation in Xero. | Xero app |
| REQ-184 | Client dashboards from GA4, Search Console and Semrush | Dashboards from daily Google and Semrush figures, or from imported files. | Live figures. | Google, Semrush |
| REQ-187 | Reviews and surveys: Google reviews, NPS survey every 6 months, review ask once per 6 months with no screening, rank by NPS/stars/satisfaction | Survey every 6 months, review request once per 6 months without screening, reviews from Google or entered by hand. | Live reviews. | Google Business Profile approval |

## Not applicable (6)

Checked again; none of them hides work.

| ID | Requirement | Why |
|---|---|---|
| REQ-002 | Go-live schedule | A schedule, not a feature |
| REQ-004 | Out of scope for the first quarter | None of it was built |
| REQ-005 | Next.js and shadcn/ui | Preferred, not required. You decided to keep Laravel |
| REQ-006 | Supabase | PostgreSQL, sign-in, files and live updates exist in Laravel instead |
| REQ-010 | Vercel and Supabase hosting | Does not fit Laravel. The hosting itself is REQ-012 |
| REQ-124 | Blog posts, LinkedIn articles and PR stories | A routine for people. The brief says “no special build” |

## What was added since the previous report

- **Client messages:** a suggestion with reason and piece, five possible decisions, and a record of each one.
- **Connections:** Gmail, Google Docs, tracker sheets, Analytics, Search Console, Business Profile, Places, Xero, WhatsApp, WordPress. One place to set them up: **Admin → Connections**.
- **Keyword gaps** from Semrush, on request.
- **Lead finder:** reviews and traffic together, and proposal pages if asked.
- **Exchange rates** from the European Central Bank, off until you decide.
- **Clients without a Team Leader:** warning, filter, and a count on the dashboards.
- **Staging:** a copy that cannot reach anyone, with its own checks.
- **Speed:** the task list answers in about 64 instead of 227 milliseconds under load.
