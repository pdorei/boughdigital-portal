# Outside services: how to connect them

Status on 27 December 2026. Every connection below is written and tested with invented answers. **None was used with a real account yet.** Which requirements wait for each service is in the [external blocker checklist](external-blocker-checklist.md).

- **Never put a key in a document, a chat or Git.** Enter it only in the place named here. Keys entered in the portal are stored encrypted and never shown again.
- `https://PORTAL` stands for the address of the portal. Copy callback addresses from the card in **Admin → Connections**; they must match exactly.
- Connect on [staging](staging.md) first, with a test account. A staging copy reads, but never creates, sends or publishes anything outside. To test writing, use a test account on production before clients get access.
- Only Super Admins can set up the services of the agency. Each account belongs to one workspace. Per-client settings are under **Client → Integrations** and need the workspace Admin.

## Overview

| Service | Where the keys go | Outside approval | Start |
|---|---|---|---|
| [Mail account](#mail-account) | `.env` | SPF, DKIM and DMARC at your domain host | First |
| [Claude](#claude) | Admin → Connections | No | First |
| [Google sign-in](#google-sign-in) | `.env` | No, when “Internal” | First |
| [Google Workspace](#google-workspace-gmail-drive-docs-sheets) | Admin → Connections | No, when “Internal”. Otherwise verification by Google | Now |
| [Analytics and Search Console](#google-analytics-4-and-search-console) | The Google connection, and each client | Each client gives read access | Now |
| [Business Profile](#google-business-profile) | The Google connection, and each client | **Approval by Google** | Now, it is slow |
| [Google Places](#google-places) | Admin → Connections | No; needs billing | Later |
| [Semrush](#semrush) | Admin → Connections | A plan that includes the API | Early |
| [Xero](#xero) | Admin → Connections | Your Xero administrator | Later |
| [WhatsApp](#whatsapp) | Admin → Connections | **Business verification by Meta** | Now, it is slow |
| [WordPress](#wordpress) | Client → Integrations | Each client | Later |
| [Slack](#slack) | Admin → Connections | Your Slack administrator | Any time |
| [Upwork](#upwork) | Admin → Connections | Scopes from Upwork | Any time |
| [S3 storage](#s3-storage) | Admin → Settings | No | With the server |
| [Exchange rates](#exchange-rates) | `.env` | No account needed | After your decision |

After a change in `.env` run `php artisan config:clear` and restart the workers.

## Mail account

| | |
|---|---|
| Account | SMTP or a mail service for your domain |
| Enter | `MAIL_*`, `PORTAL_SENDER_NAME`, `PORTAL_SENDER_ADDRESS` (postal address, required for outreach) |
| Outside | SPF, DKIM and DMARC records |
| Used for | Password resets, sign-in links, copies of notifications; client email and outreach if Gmail is not used |
| Safe test | Ask for a sign-in link to your own address. Then set `PORTAL_OUTBOUND_MAIL=mail` and approve one email to yourself |
| Stop | `PORTAL_OUTBOUND_MAIL=dry_run` |

Before sending goes live, look at **Sales → Send schedule**: planned outreach starts leaving at once.

## Claude

| | |
|---|---|
| Account | Anthropic Console, with billing |
| Enter | API key and monthly limit on **Admin → Connections** |
| Used for | Briefs, drafts, scores, message suggestions, proposals, reports, Ask Bough |
| Check | The card shows connected; **Admin → Operations** shows cost per step |
| Safe test | A low limit and an invented client. Run one of each step and read the answers |
| Without it | Every step can be done by hand |

Client text is sent to Anthropic. Agree that with your clients first.

## Google sign-in

| | |
|---|---|
| Account | A project in Google Cloud, consent screen “Internal” |
| Credentials | OAuth client of type “Web application” |
| Scopes | `openid`, `email`, `profile` |
| Callback address | `https://PORTAL/auth/google/callback` |
| Enter | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_WORKSPACE_DOMAIN` |
| Safe test | Sign in with a known account, then with one from another domain. The second must be refused |

It never creates an account and does not replace two-factor.

## Google Workspace: Gmail, Drive, Docs, Sheets

| | |
|---|---|
| Account | The shared mailbox, for example the marketing address, and the same Google Cloud project |
| Switch on | Gmail API, Google Drive API, Google Sheets API |
| Credentials | OAuth client of type “Web application” |
| Callback address | `https://PORTAL/admin/connections/google/callback` |
| Enter | Workspace, client ID and secret on **Admin → Connections → Google Workspace**, then **Connect** and sign in as the mailbox |
| Outside | “Internal” apps need no verification. For others, Google checks `gmail.send` (sensitive) and `gmail.readonly` (restricted, with a security assessment) |

| Scope | For |
|---|---|
| `gmail.send` | Approved client email and outreach |
| `gmail.readonly` | New mail into the inbox, every minute |
| `drive.file` | Briefs and drafts as Google Docs. The portal sees only files it made |
| `spreadsheets` | Tracker sheets of clients |

The card shows which of them were allowed. To ask for fewer, set `PORTAL_GOOGLE_SCOPES`.

| Step | Safe test |
|---|---|
| Reading | Write to the mailbox from a private address. The message appears once in the inbox. Mail from before the connection stays in Gmail |
| Sending | Set `PORTAL_OUTBOUND_MAIL=gmail`. Answer that message, approve it, and check that it arrives in the same conversation |
| Docs | On an invented client, open a piece and make a Google Doc of its brief |
| Sheets | Copy a tracker, share it with the mailbox, enter the link under **Client → Integrations → Google Sheet**. Change a title on each side and wait 15 minutes. If both sides changed, the portal wins |

## Google Analytics 4 and Search Console

| | |
|---|---|
| Switch on | Google Analytics Data API, Search Console API |
| Scopes | `analytics.readonly`, `webmasters.readonly` |
| Outside | Each client gives the mailbox read access to its property |
| Enter for each client | Analytics: property ID, numbers only. Search Console: the property as shown there, for example `sc-domain:client.com` |
| Used for | Dashboards, page figures, return on content, satisfaction score |
| Safe test | Use your own website first. Choose **Read now** and compare one day with Google |
| Without it | Import a file under **Performance** |

Figures are read every day at 18:00 UTC, the first time for 90 days. Compare “enquiries” with care: the names of the Analytics figures are from Google’s documentation and were not confirmed with a live answer.

## Google Business Profile

| | |
|---|---|
| Outside | Ask Google for access to the Business Profile APIs. Until then every call is refused |
| Scope | `business.manage` |
| Enter for each client | Location, as `accounts/123/locations/456` |
| Used for | Import of Google reviews |
| Safe test | Your own profile. The number and stars must match |
| Without it | Enter reviews by hand |

Not confirmed with a live answer: the names of the review fields.

## Google Places

| | |
|---|---|
| Account | The Google Cloud project, with billing and a daily limit |
| Switch on | Places API (New) |
| Credentials | API key, limited to that API and to the server’s address |
| Enter | Workspace and key on **Admin → Connections → Google Places** |
| Used for | **Sales → Lead finder** |
| Safe test | Search for 2 businesses without proposal pages. Nothing is sent. Look at the cost in Google Cloud |

Google allows only its place ID to be stored. Names and addresses come from each business’s own website.

## Semrush

| | |
|---|---|
| Account | A plan with API units |
| Enter | Key on **Admin → Connections → Semrush**. `SEMRUSH_API_KEY` in `.env` is used when nothing is entered there. `SEMRUSH_DATABASE` is the country, `SEMRUSH_MONTHLY_UNITS` the most units a month |
| Used for | Positions, competitors, keyword gaps, proposals, lead finder |
| Safe test | A small monthly limit, one client. Compare three keywords and the units used with Semrush |
| Without it | Import a file under **Performance** |

One keyword gap search costs up to 8,000 units. Semrush calls this version of its API (3) outdated for new projects, so ask them how long it stays available. How it combines several competitors, and the answer of Position Tracking (Business plan), were not confirmed with a live answer. Its terms allow keeping data for one month unless Semrush agrees in writing; the portal keeps the history, so ask for that permission.

## Xero

| | |
|---|---|
| Account | An app at developer.xero.com, type “Web app” |
| Scopes | `openid profile email offline_access accounting.transactions accounting.contacts`. If Xero offers your app narrower ones, set `PORTAL_XERO_SCOPES` |
| Callback address | `https://PORTAL/admin/connections/xero/callback` |
| Enter | Workspace, client ID, secret, and the account codes for sales and writer costs, then **Connect** and choose one organisation |
| Enter for each client | Contact name or ID in Xero |
| Used for | Client invoices and writer bills as drafts, payments read every hour |
| Safe test | **Connect Xero’s demo company, not your books.** Send one invoice, check total and tax, approve and pay it there. It becomes Paid in the portal within the hour. Before you connect your own organisation, disconnect the demo company in Xero: the portal accepts only one |

The portal only makes drafts. A person approves them in Xero, and no money moves from the portal.

## WhatsApp

| | |
|---|---|
| Account | Meta business account, an app with WhatsApp, a phone number |
| Outside | Business verification by Meta |
| Credentials | Phone number ID, lasting access token of a system user, app secret, and a verify token you make up |
| Permission | `whatsapp_business_messaging` |
| Webhook address | `https://PORTAL/webhooks/whatsapp`, field `messages` |
| Enter | **Admin → Connections → WhatsApp** first, then the webhook at Meta |
| Used for | Client messages in the inbox, replies after approval |
| Safe test | Meta’s test number and your own phone. Reply within 24 hours; later ones are refused by WhatsApp |

Replies also need `PORTAL_OUTBOUND_MAIL` on `mail` or `gmail`. Photos, documents and voice notes are copied into private storage.

## WordPress

| | |
|---|---|
| Account | A user on the client’s site with the role Author or Editor, not Administrator |
| Credentials | An application password (Users → Profile). The site needs HTTPS |
| Enter for each client | Address of the dashboard, user name, application password |
| Used for | **Upload queue → Put on the site as a draft** |
| Safe test | A test site first. The piece must appear as a draft and must not be public |

It never publishes. A person does that on the site and records the address in the portal.

## Slack

| | |
|---|---|
| Credentials | Incoming webhook for one channel |
| Enter | **Admin → Connections → Slack**, or `PORTAL_SLACK_WEBHOOK_URL` in `.env` |
| Used for | Copies of staff notifications, by personal choice |
| Safe test | A private channel. Switch it on in your profile and cause one notification |

Everybody in the channel can read the copies.

## Upwork

**Super Admins only.** No other role sees or uses it.

| | |
|---|---|
| Account | The freelancer account, with an API key |
| Scopes | Reading jobs and own proposals; “Submit Proposal” only if you want to send from the portal |
| Callback address | `https://PORTAL/admin/upwork/oauth/callback` |
| Enter | Client ID and secret on **Admin → Connections → Upwork**, `UPWORK_DRIVER=graphql` in `.env` |
| Used for | Job search, drafts, confirmed proposals |
| Safe test | **Check schema**, then one search. Do not send a proposal as a test: it is real and costs Connects |

Messages, results and contracts are read only when a server setting allows it, Upwork approved the permission and a Super Admin pressed **Check access**. All of it is off. Upwork allows storing its data for 24 hours. Switch on removal under **Prompts and services → Data retention** first: until then the portal collects nothing. See [data-retention.md](data-retention.md).

## S3 storage

| | |
|---|---|
| Account | A private bucket with public access blocked, encryption and versioning |
| Permissions | `GetObject`, `PutObject`, `DeleteObject`, `ListBucket` on that bucket only. The policy is in [storage-configuration.md](storage-configuration.md) |
| Enter | **Admin → Settings → File Storage** |
| Used for | Documents, attachments, logos |
| Safe test | A test bucket. **Test Connection**, then upload and open a document. Its plain address must be refused without a link from the portal |

## Exchange rates

The European Central Bank publishes daily rates without an account. `PORTAL_FX_SOURCE=ecb` fills in each week that is missing. Compare the first week with your bank under **Accounting → Exchange rates**.

## Suggested order

1. Server, mail account, Claude, S3.
2. On the same day: apply to Google Business Profile and Meta. They take longest.
3. Google Workspace, Analytics and Search Console.
4. Semrush, Slack.
5. Xero with the demo company, then your own.
6. WordPress, WhatsApp, Places.
