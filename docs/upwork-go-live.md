# Upwork: connect and first test

For Robert, and for whoever sits next to them. Nothing here sends a proposal or a message.

## Before Monday

| # | What | Who |
|---|---|---|
| 1 | Release this version of the portal. The callback address belongs to the live portal, so connecting only works there | Developer |
| 2 | Check that the server has `UPWORK_DRIVER=graphql` and `UPWORK_REDIRECT_URI` set to the callback address below | Developer |
| 3 | Check that the scheduler runs, see [Commands](#commands) | Developer |
| 4 | Read Upwork's [API terms](https://www.upwork.com/legal#api) in a browser | Robert |
| 5 | Agree to switch on the removal of Upwork data. Without it the portal does not search | Robert |

## Connect

1. **Delete the old keys and create a new one** in the [Upwork API Center](https://www.upwork.com/developer/keys/apply). The new key is of the type **OAuth 2.0**.
2. **Callback address.** Copy it from the portal: **Admin → Connections → Upwork**, step 2. It must be exactly the same on the key. For the live portal it is:

   `https://portal.boughdigital.com/admin/upwork/oauth/callback`
3. **Permissions.** Choose these on the key:

   | Permission at Upwork | Needed |
   |---|---|
   | Common Entities - Read-Only Access | Now |
   | Read marketplace Job Postings | Now |
   | Ad Credits and Connects Information - Read-Only Access | Optional, shows the Connects balance |
   | Submit Proposal | Later. Leave it out for the first test |

4. **Save the key.** In the portal, fill in client ID and secret and press **Save API key**. Never put them in an email, chat or document.
5. Press **Connect Upwork**, sign in with the freelancer account and allow access.

If you change permissions later, connect again. Upwork ends the old sign-in.

## First test

Read only. Stop at the first step that fails and send the message on the screen to the developer.

**First check that these are off:** **Upwork → Search settings**: "Check for jobs automatically" and "Allow sending approved proposals through the Upwork API".

| Step | Do this | Good when |
|---|---|---|
| 1. Connection test | **Connections → Upwork → Test connection** | "Upwork connection works", with the right name |
| 2. Permission check | **Check permissions** | Both permissions that are needed now say **Granted** |
| 3. One small search | See below | The check ends with **Done** |

Steps 1 and 2 use up to 5 calls together. The portal allows itself 500 a day.

**The small search**

1. **Admin → Prompts and services → Data retention → Upwork → Preview.** It shows what would go. On the first day that is nothing.
2. Press **Change** and choose **Remove it**, 1 day. From now on the portal checks every hour and removes Upwork data before it is a day old. A longer time needs the written permission of Upwork, with its date and a note. Removed data cannot be brought back.
3. **Upwork → Categories:** give one category two keywords.
4. **Upwork → Overview → Check for new jobs.** Choose that one category. The dialog shows how many calls it needs.
5. Wait for the result. It starts within a minute.
6. Open two or three jobs on Upwork and compare the title and budget.

Without a Claude key every job goes to **Review**. That is right for this test. With a key, job texts go to Claude: add one only after that is agreed.

## When something fails

| Message | What to do |
|---|---|
| Upwork shows its own error page | The client ID or the callback address on the key is wrong |
| The Upwork key is wrong | Enter client ID and secret again |
| The callback address is wrong | Copy the address from the portal to the key |
| Permission was refused | Press **Connect Upwork** again and allow access |
| Missing on the Upwork key | Add the named permission, then connect again |
| The connection has expired | Press **Reconnect** |
| Could not reach Upwork | Try again in a few minutes. The connection is kept |
| Rate limit | Wait. The page shows until when |
| Worker or scheduler not seen | The developer checks the commands below |
| The schema check did not confirm these fields | Press **Check schema** and send the result to the developer |

Every test is kept under **Connections → Upwork → History**.

## Disconnect and undo

| To undo | Do this | What stays |
|---|---|---|
| The connection | **Connections → Upwork → Disconnect** | The key, jobs and proposals. Connecting again needs no new key |
| The access at Upwork | Remove the app, or delete the key, in your Upwork account | Nothing works until there is a new key |
| Searching | Disconnect, or disable every category | Everything saved |
| The found jobs | Wait. They go within a day while removal is on. **Remove now** takes only what has expired | Your own letters, bids and answers |
| Removal | **Data retention → Change → Only count it** | What is already gone stays gone, and searching stops |

Leave removal on after you disconnect, until the last Upwork jobs are gone.

## Commands

**On the server:** one cron line, with the real path. It also runs the queue when `QUEUE_CONNECTION=database`.

```
* * * * * cd /path/to/portal && php artisan schedule:run >> /dev/null 2>&1
```

**On a developer's computer:** one of these, in its own window. Stop it with Ctrl+C.

```
php artisan schedule:work
php artisan queue:work --queue=upwork --tries=1
```

The first runs everything the portal does by itself, like the server. The second runs only Upwork checks and is enough to try one; the page then still says that the scheduler was not seen.

**Upwork → Overview** shows when both were last seen, the last check, its error and the next check.

## Test scoring with an invented job

This uses an invented job and an invented profile. Nothing of Upwork is involved.

```
php artisan upwork:try-claude
php artisan upwork:try-claude --live
```

The first only shows what would be sent. The second asks before it sends two questions to Claude, and costs money. Run it only after approval and with a Claude key on Connections. It saves no job or proposal.

## Still off after this test

Automatic checks, sending through the API, and reading messages, results and contracts. Each needs its own decision.
