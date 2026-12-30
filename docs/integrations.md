# Integrations

State and setup: [2027-integration-status.md](2027-integration-status.md) and [external-credentials-checklist.md](external-credentials-checklist.md). HubSpot, Google Ads and Screaming Frog are not built.

## How connections are built

| Part | Where |
|---|---|
| Accounts of the agency: Google, Xero, WhatsApp, Places | `ServiceConnections`, stored in `platform_integrations`, one workspace each |
| What a client adds: property, sheet, site | `client_integrations`, Client → Integrations |
| Calls to each service | `app/Services/Connectors` |
| Background work | `app/Jobs/Connectors`, queue `connectors` |

- A call that creates, changes or sends asks `ServiceConnections::ensureLive()` first.
- Problems are thrown as `ConnectorException` with a sentence for people, without keys or addresses.
- Credentials are encrypted and never returned by resources, MCP tools, logs or pages.

## Upwork (platform level, Super Admin only)

Official GraphQL API only (`GraphqlUpworkClient`, `UpworkProposalSubmitter`). Tests and local work use `FakeUpworkClient` (`UPWORK_DRIVER=fake`; phpunit forces it). In production `UPWORK_DRIVER=graphql` is required: an unset driver stops Upwork work with an error (`UpworkDriver`) rather than silently using fixtures.

Field references below are line numbers in the Upwork GraphQL reference saved outside the repo at `/Users/mac/Websites/BoughDigital/upwork-docs/upwork-graphql-docs.html` (SpectaQL export). It is not copied into the repo.

### Credentials

- The API key (client ID and secret) is entered on **Admin → Connections** and stored encrypted with the OAuth tokens in `platform_integrations.credentials`. It is not read from `config/` or `.env`. The secret is never returned; the UI only sees `app_client_id_configured` / `app_secret_configured`.
- Changing the client ID while connected drops the tokens; Upwork has to be connected again. Disconnecting keeps the API key.
- OAuth: authorize URL (docs 1686), token endpoint (docs 1725). The callback URL to register on the key is shown on Connections, with the setup steps.
- **Check permissions** (`UpworkPermissions`) asks one small question per permission and shows granted, missing or not checked. Submit Proposal cannot be checked without sending. Every connection test and permission check is in the history.
- First connection, first test and undo: [upwork-go-live.md](upwork-go-live.md).

### Daily budget and rate limits

- `UpworkApiBudget` counts **every** Upwork request in `upwork_api_usage` before it is sent: search, job details, token exchange/refresh, account name lookup, connection test, schema check, identity lookup and proposal submit.
- At most 500 calls a day (`config/upwork.php` → `budget.daily_calls`); search and job details stop at 450 so calls stay free for sending. The day follows `UPWORK_TIMEZONE`.
- Upwork allows 300 requests a minute per IP and answers 429 when exceeded (docs 1538). On a 429 or a rate-limit error the portal stops all Upwork calls for 60 minutes (`rate_limit_cooldown_minutes`); runs record why they stopped.
- Docs 1538 also say API data must not be cached for more than 24 hours. So jobs and everything else read from Upwork are removed within a day, longer only with Upwork’s written permission on record, and nothing is collected until a Super Admin has switched that removal on. See [data-retention.md](data-retention.md).
- If automatic checking is ever switched on, runs are at least 60 minutes apart (request validation and `UpworkJobDiscoveryService::intervalMinutes()`).

### Categories

Upwork → **Categories** (`upwork_categories`, `UpworkCategoryService`). Each category has a name, an immutable slug, keywords, a description and good-fit / not-a-fit lists for Claude, proposal guidance, sample tags, an optional set of its own search filters, and a **One combined search** switch. The migration seeded Content and Website (combined search off, so they keep one search per keyword); new categories default to combined search on.

- Only **enabled** categories are searched and offered to the fit check. Claude must answer with `category_slug` (an enabled slug or `none`); `none`, an unknown or a disabled slug skips the job. The chosen category is stored on the job (`upwork_category_id`, and `track` = slug for new jobs).
- The cover letter prompt gets `{{category}}` and `{{guidance}}` (the category's proposal guidance).
- A category that jobs use cannot be deleted; disable it instead.

### Search filters

Upwork → **Search settings** holds the global filters; a category can replace them with its own (`UpworkSearchFilters::effective`). Filters: payment type (fixed / hourly / both), minimum fixed budget, minimum hourly rate (top of the client's range), experience levels, client countries (empty = any), focus countries, and "accept any fixed budget from focus countries".

- Sent to Upwork (`MarketplaceJobPostingsSearchFilter`, docs 73453-73621): `jobType_eq` (73501, `ContractType` 64235) for fixed or hourly only; `experienceLevel_eq` (73549, enum 67583) only when exactly one level is chosen (it takes one value); `locations_any` (73555) only when client countries are set and every focus country is in that list.
- Applied in code (`UpworkSearchFilters::match`): everything else, including budget and rate. `budgetRange_eq` / `hourlyRate_eq` (73525, 73531) are not sent: whether the hourly range filter matches the top of the client's range is not documented. A job that does not state a value (no level, no country, no budget) is not excluded by that filter.
- Focus countries: a fixed-price job below the minimum budget from a focus country is kept, always goes to **Review** (never auto-accepted), is flagged "Below minimum — focus country", and if a person says Yes the proposal has an empty fixed bid that must be set before Approve. Only the fixed minimum is relaxed; the hourly floor (Fit rules, default top rate under $20 → skip) applies to every country.
- Client rating rule (Fit rules, on by default): skip when the rating is under 4.0 **and** the client has 5 or more reviews. Both numbers are editable. Clients with fewer reviews or no rating are never skipped by it.
- These defaults reproduce the old searches A/B/C: A = fixed ≥ $1,000, B = hourly top ≥ $25, C = any budget from Australia (now: focus countries).

### Checking for new jobs

Automatic checking is **off** unless the server sets `UPWORK_AUTOMATIC_CHECKING=true` after Upwork approved regular checks (while false, `isDue()` is always false and the settings request refuses `automation_enabled: true`). The scheduler still runs the queue worker every minute and never starts a search itself.

**Check for new jobs** (Overview and Jobs, Super Admin only, `UpworkManualCheckService`):

- Scope: all enabled categories or one. The dialog shows the estimated calls (searches + estimated details, learnt from the last 10 runs, default 2 details per search) and the calls left today.
- It cannot start (button disabled with the reason, and refused by the server) when Upwork is not connected, a check is queued or running, a rate-limit cooldown is active, today's budget cannot cover the estimate, or the last manual check was under 5 minutes ago.
- The check is queued (`upwork_runs` row with status `queued`) and the page polls `GET /admin/api/upwork/checks/{run}`: Queued… / Checking… / Done: found, new, skipped, calls used. If no worker picks it up within 2 minutes the page says the background worker isn't running (see `docs/deployment.md`); after 30 minutes the check is marked failed.
- **Compare search modes** (one category): searches it both ways once and reports found / overlap / only-in-each, so the combined-search switch can be decided with data.
- A check that breaks still scores the jobs it had stored. Overview shows the last check with its result and error, the next check, and when the worker and the scheduler were last seen.
- Each finished check logs `upwork.sync_manual`.

### Reading after a proposal was sent (locked)

`UpworkActivityClient` reads message rooms (`roomList`, `roomStories`), results of our own proposals (`vendorProposals`) and contract states (`contractList`). All are queries; nothing is sent. Each read stays off until **all** of these are true (`UpworkCapabilities`):

1. Upwork approved the permission for the API key, and the server has `UPWORK_READ_MESSAGES`, `UPWORK_READ_OUTCOMES` or `UPWORK_READ_CONTRACTS` set to true. The browser cannot change this.
2. Upwork is connected and the schema check found every field.
3. A Super Admin pressed **Check access** (Upwork → Overview) and Upwork answered. A new connection needs a new check.

Permissions: "Messaging - Read-Only Access", "Client Proposals - Read And Write Access" (the only one Upwork documents for this query), "Offer - Read-Only Access". Reads run at most every hour (rooms) or six hours (results, contracts), use at most 60 calls a day and count towards the 450, so 50 calls always stay for people.

A client message moves the lead to Replied, Hired to Won, Declined or Withdrawn to Lost. An offer is only shown. Leads never move backwards. Only states, ids and times are kept; messages are shown on request and never stored. Only the newest message of a room is compared, so a client reply that was already answered on Upwork before the next read is not seen.

### Discovery

- `marketplaceJobPostingsSearch` (docs 11324-11369; `searchType` is always `USER_JOBS_SEARCH`, docs 11332) with `pagination_eq` (73597). Per keyword: `searchExpression_eq` (73453). Combined: `searchTerm_eq.orTerms_any` (80176, "must contain at least one"), one call for all of a category's keywords. A keyword listed in two categories is searched once (except in compare mode). Results are de-duplicated by Upwork job ID.
- UNVERIFIED: how `orTerms_any` treats a multi-word phrase (as a phrase or as separate words) is not documented. Use **Compare search modes** before switching Content or Website to combined search.
- Job details (`marketplaceJobPosting`, docs 4149-4182) only for new jobs that pass the search filters and hard rules.
- Jobs the account already applied to are skipped using the search result's `applied` field (docs 32217), at no extra cost. `vendorProposals` is only used by the locked read below.
- A search result with no `id` or `ciphertext` is dropped.

### Schema-check lock

`UpworkSchemaCheck` compares the live schema with every field the portal uses. Upwork refuses a request that repeats `fields` or `inputFields` ("not asking for introspection in good faith"), so each type is one small request with one of the two lists. Every request counts in the daily budget as `schema_check`, with a 0.3 second pause in between.

| Group | Requests | Locks |
| --- | --- | --- |
| `discovery`: search, details, connection test | 20 | Searching |
| `apply`: `createJobProposal` and identity lookups | 9 (7 after `discovery`) | Sending |
| `connects`: the Connects balance | 2 (1 after another group) | Only the balance |

A full check is 28 requests. A search checks only `discovery` and sending only `apply` (and the balance). The reads that are switched on add their own types.

- **Passed**: kept for 24 hours. **Check schema** does not ask again in that time.
- **Field missing**: Upwork answered and a field is not there. The group is locked for 24 hours, or until **Check schema** finds the field.
- **Could not check**: Upwork did not answer for a type. The card names the type, the reason and the next step. The group stays locked, and the next check tries again.

Each answer is saved at once, so a check that stopped (rate limit, timeout, budget, or 20 seconds on the page) goes on where it was. The first type without an answer ends its own group only. A rate limit, a lost connection, a refused sign-in and a used-up budget end the whole check.

UNVERIFIED: the Upwork docs do not mention introspection. If Upwork disables it, the groups stay locked. The root types are asked by their usual names, `Query` and `Mutation`.

### Proposal drafting

- Prompts are written in the freelancer's own voice (Robert Reeve, "I"), never as an agency.
- `ProposalEnricher` (tag `upwork.proposal_enrichers`) lets later code add to a draft before it is saved. No enrichers exist yet.
- `ContactDetailsSanitizer` strips emails, URLs, bare domains, phone numbers, messaging handles and `@handles` from generated text and from edits. Domains in `upwork.contact_sanitizer.allowed_domains` (default `upwork.com`) are kept; the business's own domains are always removed. Each removal adds a quality flag for the reviewer. Known limit: a technology name written like a domain (for example `asp.net`) is also removed.

### Sending through the API (Apply)

Off by default (Upwork settings → **Send through Upwork**). When on:

1. A person approves the proposal (confirm step).
2. **Send to Upwork** asks the server for a single-use token (5 minutes, stored as a hash). The confirm dialog shows the job, job link, job type, bid, number of screening answers and the account it is sent as.
3. The person enters what the job costs in Connects, next to the balance and what is used today. Confirming sends `createJobProposal` once. Only one send runs at a time (cache lock plus row lock). The proposal is marked Sent only when Upwork answers `SUCCESS` with a new proposal ID; an explicit refusal (`FAILURE`, an error code, or Upwork refusing the request) returns it to Approved with the reason. Anything unclear (`PENDING`, no ID, a timeout) becomes **Outcome unknown**: it cannot be sent again until a person checked Upwork.
4. A send stuck in Submitting for 15 minutes becomes **Outcome unknown** as well.

Blocked when: Apply is off, fixture mode, not connected, not Approved, expired, no bid, the job type is not confirmed by job details or differs from the bid type, cooling down after a rate limit, no budget left, Connects rules block it, another send is running, or the `apply` schema group is locked.

Freelancer, not agency, no boost: the organization is the single `Vendor` + `SoleProprietor` entry from `companySelector`; with none or several, sending is blocked. `agencyOrgId` and `boostBidAmount` are never sent (input keys are checked against an allowlist).

| Field used | Docs line(s) |
| --- | --- |
| `createJobProposal` mutation, permission "Submit Proposal" | 22709-22771, 22721 |
| `CreateJobProposalResponse.newProposalId`, `status`, `error` | 42150-42162; status values 65088-65102; error enum 64639-64896 |
| `CreateJobProposalInput.selectedContractor` (`id`, `oDeskUserID`) | 64939; 65454, 65460 |
| `jobReference`, `chargedAmount`, `coverLetter`, `questions`, `teamOrgId` | 64945, 64951, 64963, 64969 (question 65403, answer 65409), 65017 |
| Not sent: `boostBidAmount`, `agencyOrgId` | 64999, 65011 |
| `X-Upwork-API-TenantId` header, value from `companySelector` | 1560-1564; query 13101-13117 |
| `user { id rid name }` | 16405-16421; id 51068, rid 51084, name 51097 |
| `CompanySelectorItem.title`, `organizationId`, `organizationType`, `organizationLegacyType` | 50501, 50511, 50521 (values 62851-62859), 50526 (values 62803-62809) |
| Job details `contractTerms.contractType` (HOURLY/FIXED) | 31423, 31291 |
| Screening questions `proposalRequirement.screeningQuestions` | 31226, 32941; question 33205, sequenceNumber 33210 |
| Payment verification | 33047; status 55347, paymentVerified 55352 |
| Search result fields (`id`, `ciphertext`, `title`, `description`, `applied`, budget, skills, client) | 32102-32262, 32379-32384, 31690-31720 |

UNVERIFIED mappings (the docs describe the fields but not which value to send). The schema check confirms the fields exist, not these meanings; check the first real send carefully:

- `selectedContractor.id` = `user.id`; `oDeskUserID` = `user.rid`.
- `jobReference` = the job posting `id` from search (the docs' example for `marketplaceJobPosting` uses the numeric search id, line 4138).
- `teamOrgId` and the tenant header = the freelancer's own `SoleProprietor` organization.
- `chargedAmount` = the bid (hourly rate or fixed price) in USD.
- Upwork's API does not tell what a job costs. The person enters the Connects shown on the job; more than the balance or the rest of the daily limit is refused. `connects_spent` is set when sending starts, also counts while the outcome is unknown, and is cleared when nothing was sent. The balance comes from Upwork (`connectsSummary`) when the key may read it, otherwise from Search settings.
