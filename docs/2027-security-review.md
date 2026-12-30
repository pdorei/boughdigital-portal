# Portal 2027: security review

A review of the 2027 work on 26 and 27 December 2026, by the same author who wrote it. It is not an independent penetration test.

## Summary

| Area | Result |
|---|---|
| Workspace and client separation in the application | PASS |
| Role limits on pages and APIs | PASS |
| No client email without the Team Leader’s approval | PASS, also enforced by a database trigger |
| Upwork limited to Super Admins | PASS |
| Two-factor sign-in | PASS. Required for Super Admins and Admins, with 7 days for existing ones |
| Row-level security in PostgreSQL | PASS, **on in the local database**, not in production |
| Connections to outside services: keys, sign-in, webhooks, addresses | PASS, with invented answers |
| Clients’ messages cannot move a piece without a person | PASS |
| Joining a piece without access (the earlier gap) | PASS, tested again |
| Live tests of outside services | NOT RUN |
| Independent penetration test | NOT RUN |

## Decision needed

**Replace the Upwork key.** It is in an older commit that is also on GitHub. See [Keys to replace](#keys-to-replace).

**Switch on row-level security in production too**, together with the release. It is on in the local database and everything passes with it. The steps, and how to go back, are in [postgresql-rls.md](postgresql-rls.md).

## What protects what

| Risk | Protection | Tested by |
|---|---|---|
| Reading another workspace’s records | The workspace comes from the address and membership is checked. Records are looked up inside that workspace. PostgreSQL checks again once its rules are on. | WorkspaceIsolationTest, RoleAccessTest, RowLevelSecurityTest, browser |
| Hearing about another workspace’s changes | Every subscription is checked, and messages carry no data | RealtimeTest, browser |
| Joining a piece without access | Tickets for one person and one piece, checked again every 5 seconds | CollaborationTest, browser |
| The portal being used to reach inner systems | Outside pages are read only through `PublicPage`: public addresses only, checked again after every redirect, 2 MB at most | OutsideSourcesTest |
| Staff policies or prices reaching clients | Costs, return on content and policy files need staff permissions; checked by address | RecordsAndCostsTest, browser |
| Private files | Served only after a check; links for S3 end after 5 minutes | PrivateStorageTest, browser |
| A Team Leader opening another’s client | Client grants on every list, record and API | RoleAccessTest, browser |
| Prices or margin reaching the wrong person | Stored in a separate table that is loaded only with permission | RoleAccessTest, browser |
| Internal data reaching a client | The client portal builds its own answers from a fixed list of fields | ClientPortalTest, browser |
| Email sent without approval | Approval by the client’s Team Leader, tied to the exact text, with a PostgreSQL trigger behind it | OutboxApprovalTest |
| Outreach used to email a client | Addresses of clients are refused | SalesTest |
| Stolen client logins | Encrypted; showing one needs its own permission and is logged | RoleAccessTest |
| Two-factor bypass | Nobody is signed in before the code. Codes and recovery codes work once. | SignInTest, browser |
| Sign-in link misuse | Client-only accounts, 15 minutes, one use, stored as a hash. The answer does not reveal whether an account exists. | SignInTest |
| Google sign-in by a stranger | Known staff of one domain only; never creates an account | SignInTest with fake answers |
| Quiz answers read in the browser | Checked on the server and never sent | RoleAccessTest |
| Text from a proposal running as code | Shown as plain text | SalesTest |
| A changed payment amount approved silently | Difference needs a note; approval permission is off by default | MoneyTest |

## Connections to outside services

| Risk | Protection | Tested by |
|---|---|---|
| Someone starts or finishes a connection for you | Super Admins only; each sign-in carries a random value that works once in the same session | ConnectorsTest |
| Keys shown or logged | Stored encrypted, never returned, never in activity or error texts | ConnectorsTest, browser |
| Invented WhatsApp messages | The signature is checked before the content is read; other numbers and repeats are ignored | ConnectorsTest |
| Password of a client’s site sent elsewhere | Only to the public address entered, never after a redirect | ConnectorsTest |
| A sheet row that points to another client’s entry | Every row is looked up within its own client | ConnectorsTest |
| Data of another workspace through the shared account | Each account belongs to one workspace | ConnectorsTest |
| Publishing or paying by mistake | Drafts only, one at a time, with a person’s click | ConnectorsTest |
| Staging reaching real people | Forced off in code, whatever `.env` says | ServerSettingsTest |

## Problems found and fixed during testing

| Problem | Effect | Fix |
|---|---|---|
| Rate limits shared one counter per person | Ordinary actions could block an unrelated one with “too many requests” | Each 2027 action has its own counter |
| Outreach could email an address belonging to a client | Would have bypassed Team Leader approval | Refused, with a test |
| Invoice menu offered Issue and Void without permission | The server refused it, but the button was misleading | Menu follows the permission |
| AI score message used unlimited values | Could show a score above the maximum | Uses the stored score |
| Restoring an old version could lose recent text | Lost work | The current text is always kept first |
| Revenue and upload pages returned a server error in some cases | Page did not open | Fixed, with tests |
| An empty ticket was accepted for reading a piece that was open at that moment | Someone could have read it live | Refused, with a test |
| Email attachments ignored the S3 settings | They would have been looked for in the wrong place | Fixed, with a test |
| Text typed just after a step was dropped without a warning | Lost work | The page offers it again, with a browser check |
| A linked document was silently left out of an email | The client would have missed it | Refused with a message |
| Two weaknesses in the date library `nesbot/carbon`, published on 26 December | A crafted date could keep the server busy | Updated to 3.17.0 |
| A decided message still said it was waiting | Misleading | Fixed, with a test |
| A file could be uploaded with a name that did not match its content | Misleading download name | The name is checked too |

## Found in the final phase

Two reviews of the new code and a test that sends hostile requests found these. All are fixed, each with a test.

| Problem | Effect | Fix |
|---|---|---|
| A client saw what staff had answered in the questionnaire | Internal notes reached the client | Clients see only their own answers |
| Notices about a writer's quality could go to the shared Slack channel | Private staff matter in public | They stay in the portal |
| An MCP tool could save a text without saying which version it had read | Someone's newer text could be lost | The version is always required |
| Two people saving client background at the same moment | One change was lost | Saved one after the other |
| A former client could still get an email that was already waiting | Unwanted email | Waiting emails are cancelled |
| Live sending with the mail setting `log` counted as sent | Email reported as sent although it was not | Refused |
| Return on content counted enquiries twice, and showed a return while costs were missing | Wrong figures for decisions | Counted once; no return until costs are complete |
| Odd numbers in addresses gave a server error | Error page | They give “not found” |
| One successful check cleared the error of another check of the same service | A broken connection looked healthy | Each check clears only its own error |

## Requests to the outside during tests

An early version of one test could reach the address where Upwork gives out sign-in tokens, before tests had a general stop. It used invented keys. Whether a request really left is not known: nothing in the logs shows one, and nothing in them rules it out. The local Upwork connection was already disconnected at that time, and its call counter is empty.

Four layers now prevent it:

| Layer | What it stops |
|---|---|
| `tests/TestCase.php` | Every request in an automated test that has no invented answer |
| `phpunit.xml` | Real keys, mail and storage from `.env` |
| `PORTAL_OFFLINE=true` | Everything outside this computer, for browser tests. Covers Laravel’s HTTP client, storage and mail |
| macOS sandbox around the test servers | Any other program or library, by network rule |

`OutsideRequestsTest` checks this for sign-in addresses, email, Upwork proposals, WordPress, Xero, WhatsApp, Claude, Semrush and storage. The whole suite also passed with the network blocked. The sandbox is part of the local test scripts and is not in the project.

## Keys to replace

No key or password is in the files of the project, in the build, in the logs or in test results. The search compared every real value from the settings files with all of those, and with every commit. It found one:

**The Upwork client ID and secret are in an older commit, which is also on GitHub.** They were in a text file that was deleted later, but Git keeps old versions. They are the values that are in `.env` today. Everybody who can read the repository can read them.

`docs/.env` looks like settings of the live site, among them the database password. It was never in Git and nothing in the project uses it. Because it was kept next to documents, treat its values as known. It was not deleted or changed; only your account on this computer can read it.

Do it in this order. Nothing was changed automatically.

| | Key | Steps | What people notice |
|---|---|---|---|
| 1 | Upwork | Ask Upwork for a new key and remove the old one. Enter the new one on **Admin → Connections** and connect again. Clear the old values from `.env` | Upwork is offline until it is connected again |
| 2 | Database password of the live site | Check whether the live site uses the value in `docs/.env`. Make a backup. Change it at the host, then at once in the live `.env`, and clear the cached settings | Errors for the moment between the two changes. Do it when nobody works |
| 3 | `APP_KEY` of the live site | It is the same as on this computer. Make a new one **before** real client logins are stored. If some are stored already, put the old key into `APP_PREVIOUS_KEYS`. Keep a copy apart from the backups | Everybody signs in again |
| 4 | FTP password | Change it when the FTP workflow is switched off, or now together with the secret in GitHub | Nothing |
| 5 | `docs/.env` | Put the new values in the password manager, then delete the file yourself | Nothing |

After each step: sign in, open **Admin → Operations**, test the connection, and read the log.

The old commit can only be cleaned by rewriting the history and pushing by force. That disturbs everybody’s copy and does not help against copies made earlier. A new Upwork key makes the old one worthless, so do that first; cleaning is then optional.

Git excludes all `.env.*` files except the example, database dumps, backups and certificates.

## Rules of other companies

- **Upwork** allows storing its data for 24 hours. The portal keeps it no longer, unless a Super Admin records Upwork’s written permission.
- **Semrush** allows it for one month without written consent.
- The portal now removes expired data by itself. It collects nothing from either service until a Super Admin switches that removal on.
- Semrush does not allow its data as input for AI without consent, so Claude does not get it.
- What is still open with both services is in [data-retention.md](data-retention.md#to-settle-with-the-services).

## For an independent test

| | |
|---|---|
| Where | Staging, with invented data, never production |
| Accounts | One of each role in two workspaces, plus one Super Admin |
| Look first at | Workspace and client separation, joining a piece live, approval of client email, two-factor, connections and the WhatsApp webhook, file downloads, public proposal and invoice pages, MCP |
| Give them | This page, [postgresql-rls.md](postgresql-rls.md), the [role matrix](2027-role-permission-matrix.md) and [workflows](2027-workflow-documentation.md) |

## Known limits

- Email approval checks who approved and the exact text. It cannot tell whether the person read it.
- Where row-level security is off, as in production today, the application role owns the database tables, so someone with its password could remove the trigger.
- Uploaded files are not scanned for viruses.
- Claude receives client text when it is connected. Agree with clients that this is acceptable before connecting it.
- `composer audit` and `npm audit` report no known vulnerability as of this date.
- The deployment workflow uses unencrypted FTP. A safer way is prepared in [deployment-strategy.md](deployment-strategy.md).
- The Slack copy goes to one shared channel. Everyone there can read it.
