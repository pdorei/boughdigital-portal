# How long data of Upwork and Semrush is kept

Access to an API is not permission to keep its answers. This page says what each service allows, what the portal stores, and how it is removed. It is not legal advice: the points under [To settle](#to-settle-with-the-services) need an answer from the service itself.

**State on 27 December 2026:** nothing of Upwork or Semrush is stored in the local database, collection is off, and removal is set to **Only count it**. Nothing has been deleted.

## What the services allow

Read on 27 December 2026.

| | Upwork | Semrush |
|---|---|---|
| Longest time | 24 hours, longer only with written permission | One month, longer only with written consent (§3.3) |
| Use by AI | Not confirmed. No clear text found | Not allowed without written consent (§3.3 r) |
| Showing it to clients | Not applicable: Super Admins only | Unclear. The terms speak of internal use (§3.2) |
| Source | Upwork’s own API document, sections on caching and limits | [Terms of service](https://www.semrush.com/company/legal/terms-of-service/), updated 25 August 2026 |
| Read in full | **No.** Upwork’s [API terms](https://developer.upwork.com/api-tos.html) refuse automated reading. Somebody has to read them in a browser | Yes |

A search summary of Upwork’s API terms also says that data must not be fetched again only to restart the 24 hours. That could not be checked in the text itself.

## What is removed and what stays

| Service | Removed when it expires | Stays |
|---|---|---|
| Upwork | Jobs without a proposal, with their decisions | |
| Upwork | Title, text, budget, client details and questions of jobs we wrote a proposal for | Our letter, bid, answers and result |
| Upwork | Replies, results and contract states read from Upwork; notes of checks | Date and count of each check |
| Upwork | Job titles in older activity | Who did what, and when |
| Semrush | Keyword positions, traffic and keyword counts | Positions of Search Console and of your own files |
| Semrush | Volume, difficulty, cost and intent of a keyword | The keyword, when somebody typed, imported or follows it |
| Semrush | Monthly figures of domains. They are bought on day 1 to 28 only: those of the 1st expire around the 30th, and buying them again would cost a second time for the last hours of the month | |
| Semrush | Search figures of leads and on proposal pages | The lead, and figures somebody typed |
| Semrush | Figures behind plans and strategies | The text that somebody accepted |

Data that people wrote, chose or measured themselves does not expire. An imported file counts as Semrush data only when the box **This file is an export of Semrush** is ticked, so tick it.

## Settings

**Admin → Prompts and services → Data retention**, Super Admins only.

| Setting | Meaning |
|---|---|
| Only count it (now) | Counts expired data once a day. Removes nothing. Nothing can be collected |
| Remove it | Removes expired data every hour. Only now can collection start |
| Days to keep it | 1 day for Upwork, 30 days for Semrush. Longer only with the permission below |
| Written permission of Upwork | Its date, and a note of who gave it and where it is kept. Both are needed. Allows up to 30 days |
| Written consent of Semrush | Where the consent is kept. Allows up to two years |
| Consent covers AI | Without it, Claude never gets Semrush figures, in the portal or over MCP |

- Data goes a little before the limit: 4 hours early for Upwork, so three missed runs do no harm, 12 hours for Semrush.
- If removal has not worked for 6 hours, collection stops by itself.
- **Preview** lists what would go and what stays, and changes nothing. **Change** shows the same list. Each run is listed with its counts, and each change of a setting is in the activity log.
- The limits are in [config/retention.php](../config/retention.php). Raise them only with written permission.
- A longer time that was saved without a permission counts as 1 day. The page says so until the permission is recorded.

## What this costs

- Without consent, Semrush figures cannot be compared with those of more than a month ago. Search Console and Analytics figures are not affected.
- After a day, a proposal shows our letter and result, but no longer the job it was for.

## To settle with the services

- [ ] **Semrush:** written consent to keep figures longer than a month, to use them with Claude, and to show them to clients in the portal and in reports.
- [ ] **Upwork:** read the API terms in a browser. Ask for permission to keep job data with our own proposals, and whether job texts may be sent to Claude.
- [ ] **Upwork:** ask whether the number of our own proposal may be kept. The portal keeps it, to avoid sending twice.
- [ ] **Reports:** documents and files saved by people can contain Semrush figures. The portal cannot find those. Agree how long they are kept.
- [ ] **Backups:** removed data stays in database backups until they expire. Keep that time in mind when you answer the services.

## For developers

- Rules: `ProviderRetention`. Counting and removing: `ProviderDataSweep`. Both are in `app/Services/Retention`.
- Every new call to Upwork or Semrush first asks `ProviderRetention::blocked()`.
- Every new place that stores Semrush figures marks them (`SemrushData`) and is added to the sweep.
- Every text for Claude that may hold Semrush figures checks `ProviderRetention::aiMayReadSemrush()`.
- Tests: `tests/Feature/Security/DataRetentionTest.php` and `UpworkRemovalScopeTest.php`, which compares every table before and after.
