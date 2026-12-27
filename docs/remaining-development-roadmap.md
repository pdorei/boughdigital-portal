# Remaining development roadmap

State on 27 December 2026. Working folder on top of commit `82649dc`; nothing is committed. All approved development that needs nothing from outside is done. What is left is a decision, an account, a server or a check with a real service. Each requirement is in the [completion tracker](2027-completion-tracker.md).

## 1. Your decisions

| # | Question | Until then |
|---|---|---|
| 1 | What postal address and business name go in commercial email? | Live outreach is refused |
| 2 | Who is the Team Leader of each existing client? Both clients in development have none | Nothing can be released to them |
| 3 | Business number, address and bank details for invoices? | Invoices show no payment details |
| 4 | Which hosting? (REQ-012) | Live updates, writing together and background work stay off in production |
| 5 | What are the points of the 3-point check in the prototype? (REQ-167) | Built: you enter them per content type. Until then there is no such check |
| 6 | May Team Leaders or clients see the return on content? (REQ-186) | Only Admins and Super Admins see it |
| 7 | Are outreach campaigns for clients wanted, next to Bough's own sales? (OLD-11) | Not built |
| 8 | Should reading of Upwork messages, results and contracts be switched on, and automatic job checks? (REQ-073, 126) | All off. A Super Admin checks by hand |
| 9 | Is signing in to MCP by OAuth wanted? It adds the package Laravel Passport (OLD-10) | People make a token with an end date |
| 10 | How many words does a writer produce in an hour? | 300 is assumed |
| 11 | Which address do clients use for a Google review, for each workspace? | Asking for a review is refused |
| 12 | May leads be emailed without a person approving each email? | Off; a workspace has to switch it on |
| 13 | Is publishing to social media wanted? It is a separate quotation (OLD-23) | Posts are written and copied by hand |

## 2. Connect real services

On staging first, in this order. What each service needs and what to check is in the [external blocker checklist](external-blocker-checklist.md). How to connect is in the [credentials checklist](external-credentials-checklist.md). Plan time for corrections: the code has only seen invented answers.

| Order | Service | Check first |
|---|---|---|
| 1 | Mail account, then Claude with a low monthly limit | One email to yourself. A brief, a draft and a score for an invented client |
| 2 | Google account of the shared mailbox | One email to yourself, then one reply in the same conversation |
| 3 | Semrush key | Column names and units used; one Position Tracking request |
| 4 | Xero | One rate, one draft invoice and one credit note compared by hand |
| 5 | WhatsApp, Google Places, Business Profile, WordPress, Slack | Start the approvals by Meta and Google now; they are slow |
| 6 | Upwork, Super Admin only | The schema check and one search |
| 7 | The agency file with 1,560 leads, and one Screaming Frog export | The first 20 rows |

## 3. Before production

1. Approve and carry out the change of the credentials in `docs/.env` ([steps](2027-security-review.md#the-file-docsenv)).
2. Order the server and replace the FTP release ([steps](deployment-strategy.md)). The present FTP upload leaves out `vendor/`, so a push to `main` would break the site.
3. Set up staging and go through [the checklist](staging.md).
4. Switch on row-level security in production ([steps](postgresql-rls.md)).
5. Have an independent penetration test done.
6. Try the real Safari, an iPhone, an Android phone and a screen reader.
7. Restore a backup on the production host once.

## 4. Older briefs

The files in `project_requirements/` are older than the 2027 brief. Your final request approved building what was left of them, as far as it does not contradict the newer brief.

| ID | Requirement | Before | Now |
|---|---|---|---|
| OLD-01 | AI scoring uses the supplied Quality Checking Prompt (06): full framework bands, client guidelines, justification per category, issue list, edit workload, draft feedback to writer | COMPLETE AND VERIFIED | COMPLETE AND VERIFIED |
| OLD-02 | Writer self-check uses the supplied writer prompt (07): 5-category score, justification table, Pathway to 100 list | COMPLETE AND VERIFIED | COMPLETE AND VERIFIED |
| OLD-03 | Blog Article Writer prompt (03): banned AI words, no em dashes, 3-4 information gain angles, keyword density rules, outline first | COMPLETE AND VERIFIED | COMPLETE AND VERIFIED |
| OLD-04 | Competitor Comparison Writer prompt (04), 8 comparison categories, for client-vs-competitor articles | NOT BUILT | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-05 | Content Strategy Generator (05): 10-section strategy from Semrush files (SWOT, personas, ranking distribution, intent, gap, action plan) plus editorial calendar | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-06 | House style on every AI output: no em dashes, banned AI word list, plain English, sent as a standard system instruction | COMPLETE AND VERIFIED | COMPLETE AND VERIFIED |
| OLD-07 | Per-client AI configuration (tone, preferences, industry context, URLs, instructions) injected into every AI call for that client | COMPLETE AND VERIFIED | COMPLETE AND VERIFIED |
| OLD-08 | MCP server Claude can connect to, authenticated, workspace-scoped, with audit | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-09 | MCP client and document tools: create/list/get/update client, set AI config, add competitor, overview, upload, search and create documents | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-10 | About 40 further MCP tools: calendar, articles, scoring, writers, Semrush, outreach, prompts, reports, task create/update, time | PARTIAL | PARTIAL |
| OLD-11 | Outreach campaigns of 18 types, for Bough or for a client (link building, PR, guest posts), each with contacts, limit, window, status, launch/pause | NOT BUILT | AWAITING BUSINESS DECISION |
| OLD-12 | Multi-step sequences: Day 0/3/7/14 follow-ups with delays and conditions, sent automatically until a reply | COMPLETE AND VERIFIED | COMPLETE AND VERIFIED |
| OLD-13 | Reusable email templates with variables ({{first_name}}, {{company_name}}…), fallbacks and preview | NOT BUILT | COMPLETE AND VERIFIED |
| OLD-14 | Several sending accounts (SMTP or Gmail) with own daily limit, signature, test and health | NOT BUILT | SUPERSEDED |
| OLD-15 | Reply detection: match a reply to its contact, stop waiting emails, set status Replied, notify | CODE COMPLETE — LIVE VERIFICATION PENDING | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-16 | Bounce detection: hard/soft bounce, mark address invalid, stop further sends, flag for a new address | CODE COMPLETE — LIVE VERIFICATION PENDING | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-17 | Block whole domains or addresses by hand (blacklist / do not contact), with reason | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-18 | Open/click tracking, warm-up period, test email before launch, pipeline conversion rates, CSV export of results | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-19 | Agency list: tier and priority score to order outreach, 80 industry categories, saved import mappings | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-20 | AI hook per prospect: website read, matched to Robert's past clients, quality check of the email before approval | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-21 | Link prospect database and record of links obtained per client, searchable by industry and authority | NOT BUILT | COMPLETE AND VERIFIED |
| OLD-22 | Generate posts for Facebook, Instagram, X and LinkedIn from a client's web pages, in the client's voice | NOT BUILT | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-23 | Publish approved posts automatically through Meta, X and LinkedIn, with Canva designs, schedule per platform and results | NOT BUILT | NOT APPLICABLE |
| OLD-24 | Upload Screaming Frog crawls, detect issues, compare with competitors, create tasks from issues | NOT BUILT | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-25 | Generate a technical SEO audit document from crawl or Semrush site audit data | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-26 | Monthly domain snapshots of client and competitors: traffic, keywords, authority, backlinks, branded split, month-on-month flags; answers cached 7 days / 24 hours | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-27 | Report builder: choose client, report type and sections, get a rendered report, download as Word/PDF or Google Doc | PARTIAL | COMPLETE AND VERIFIED |
| OLD-28 | Scheduled monthly and weekly client reports created without a person | COMPLETE AND VERIFIED | COMPLETE AND VERIFIED |
| OLD-29 | Log hours against coloured task categories, and show retainer use: hours allocated, used and left, with rates per kind of work | NOT BUILT | COMPLETE AND VERIFIED |
| OLD-30 | Export calendar to Google Sheets in the three client formats (persona, funnel stage, business goal, KD, meta, schema, FAQ, internal links) | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-31 | Weekly figures per published piece; flag weak pieces (over 30 days old, under 100 views); suggest what to write next with reasons | PARTIAL | CODE COMPLETE — LIVE VERIFICATION PENDING |
| OLD-32 | Search rated articles across all clients by industry, topic, score and writer, for proposals and allocation | PARTIAL | COMPLETE AND VERIFIED |
| OLD-33 | Rank writers by score, output and content results; employee of the month | PARTIAL | COMPLETE AND VERIFIED |
| OLD-34 | Performance process: feedback emails by tier, alert when the average drops, warning, release and dormant (3 months) emails | PARTIAL | COMPLETE AND VERIFIED |
| OLD-35 | Client module (19): business background and priorities, allow client uploads toggle, folder set per client, Google Ads and CRM access | PARTIAL | COMPLETE AND VERIFIED |
