# Portal 2027: workflows

How work moves through the portal, who may move it, and what the server checks. Each move is checked on the server; the buttons on screen only reflect what the server would allow.

## Planning a month

1. Import a keyword file under **Performance**. A column named after a competitor's domain gives the gaps.
2. **Editorial calendar** proposes the next months, sized to the client's words a month. With Claude, keywords are grouped into topics and every content type can be planned. Without it, a fixed rule proposes the pieces. Nothing is saved until a person accepts the plan. A month that is full is refused.
3. Doing it again replaces only its own proposals that nobody has changed. What people planned stays.

## Delivery of a piece

`DeliveryWorkflowService` is the only code that changes a stage. Each change is stored in `article_transitions` with the person, the old and new stage, the time and the note.

| Action | From | To | Who | Must be true first |
|---|---|---|---|---|
| Start delivery | Calendar entry or draft article | Not started | Admin, Team Leader | The piece is not already in delivery |
| Brief ready | Not started | Brief ready | Admin, Team Leader | The brief has a summary or an outline |
| Start writing | Brief ready | Writing | Assigned writer, Admin, Team Leader | A writer is assigned. Typing in the editor also starts it. |
| Submit | Writing, Revisions | Submitted, then AI check, then TL edit | Assigned writer, Admin, Team Leader | The piece has text |
| Request revisions | TL edit | Revisions | Admin, Team Leader | A note |
| Send to client | TL edit | Client review | **Only the client's own active Team Leader** | A Team Leader score for the current version |
| Approve | Client review | Approved | The client, or their Team Leader recording it with a note | — |
| Ask for changes | Client review | Revisions | The client, or their Team Leader | A note |
| Deliver | Approved | Delivered | Admin, Team Leader | The way the client gets the piece. An email waits for the Team Leader |
| Publish | Approved, Delivered | Published | Admin, Team Leader, VA | Client approval and the live URL |
| Reopen | Approved, Delivered, Published | Revisions | Admin, Team Leader | A note |

- The text is locked while a piece is being checked, reviewed or approved. An edit after scoring needs a new score.
- The AI check cannot block a piece. If Claude is not connected or fails, the piece goes to the Team Leader without an AI score.
- Autosave sends the version it started from. If someone else saved in the meantime, nothing is overwritten and the writer sees a conflict message.
- The writer’s rate is fixed on the piece when it is assigned. Later rate changes do not alter agreed pay.
- **Brief and draft:** one click writes them in the background and puts them in the piece. Text that someone changed meanwhile is never overwritten.
- **After publishing**, the keywords and the address of the piece are followed. Its results show for staff, the writer and the client. If the client has no contact address, the Team Leader is told.
- The older article screens cannot skip these steps once a piece is in delivery.

## What a client may see

Nothing new reaches a client without their own Team Leader.

| What | Where it waits |
|---|---|
| A piece | In the delivery steps above |
| An email | Outbox |
| A survey, a shared document, a shared task | **Inbox → Outbox**, as a release (`ClientReleaseService`) |
| Planned content in the calendar | **Inbox → Outbox**, one release for the whole plan of a client. Entries the Team Leader adds show at once. A changed title or keyword waits again; a changed date does not. Starting work on an entry does not show it |

An Admin or Super Admin can ask for a release but not give it. If the client has no active Team Leader, the item is held and managers are told why.

## Email to a client

No email reaches a client without an approval record from the Team Leader responsible for that client.

1. A person, a delivery step or a schedule creates an email in the outbox. Its status is **Waiting**.
2. The Team Leader set on the client reads it and approves it. The approval stores who, when and a fingerprint of the content.
3. The Team Leader or an Admin sends it. The server compares the content with the approval first.

| Situation | Result |
|---|---|
| The email is edited after approval | The approval is cancelled |
| The client gets another Team Leader, or the Team Leader leaves | The approval is cancelled |
| The client has no Team Leader | The email is **Held** and managers are told |
| The Team Leader wrote the email | It still needs their approval |
| Code tries to mark an unapproved email as sent | A PostgreSQL trigger refuses it |

Sending is simulated until `PORTAL_OUTBOUND_MAIL=mail`.

### Messages to clients in test mode

This covers emails and WhatsApp replies. The Team Leader still approves each one.

| | Test mode | Real sending |
|---|---|---|
| Result in the outbox | **Simulated, not sent**, with no sent time | Sent |
| The client's message in the inbox | Open again, with "Answer simulated, not sent" | Replied |
| Answer to an email or WhatsApp message, on the client's Requests page | Not shown | Shown |
| Answer to a request the client wrote **in the portal** | Shown there, with a notice: this part is real. Only the email about it is simulated | Shown, and the email leaves |
| A piece handed over by email, Word file or Google Doc | Stays Approved | Becomes Delivered when the email leaves |
| The approval | Used up | Kept with the message |

An answer in the portal is recorded in `outbox_messages.portal_at`, apart from the email. It needs a client account that can open the page. Its text can no longer be edited.

When real sending is switched on, nothing written, approved or simulated in test mode leaves by itself. The client's own Team Leader has to approve the exact text again. `outbox_approvals.live` marks approvals given while real sending was on, and a second trigger (`outbox_requires_current_approval`) refuses a message without one.

### Reminders about an overdue invoice

1. The portal drafts one at 7, 14 and 21 days overdue. It never names the amount, because the Team Leader reads it.
2. A Super Admin approves it first.
3. The client's Team Leader approves the exact same text, and it can leave.

| What happens | Result |
|---|---|
| Somebody changes or holds it | Both approvals are needed again |
| The invoice is paid or voided, here or in Xero | Cancelled, with the reason in the outbox |
| The invoice is paid while the reminder is being sent | The invoice is checked and locked first, so the reminder is cancelled |
| The next step arrives before this one left | The older one is cancelled |
| Somebody writes one by hand on a day a step is due | It counts as that step |

### Emails to leads in test mode

| | Test mode | Real sending | Sent elsewhere by a person |
|---|---|---|---|
| Result of the email | Simulated | Sent, or Failed | Recorded as a message |
| Lead becomes Sent, last contact is set | No | Yes | Yes |
| Counts in Sent today, the funnel and results | No | Yes | Funnel and results |
| Takes a place in the daily limit | Of a separate test count | Yes | No |
| Follow-ups | Simulated only | After real emails only | None |

When real sending is switched on, emails that test mode planned become drafts that a person has to check and schedule again. Automatic follow-ups to a simulated email are cancelled. A warm-up starts counting at the first real email.

## Incoming messages

Messages come from the client portal, Gmail, WhatsApp, or are added by hand. Gmail and WhatsApp need their connection. Upwork messages never reach this inbox: Upwork is for Super Admins only.

| Label | What happens |
|---|---|
| New request | A task is suggested. **Make a task** asks for the title, owner and due date; nothing is made before that |
| Billing | Goes to an Admin |
| Complaint | Goes to the Team Leader, and managers are told |
| Reply from a lead | The lead becomes Replied and its planned emails are cancelled |
| Approval or revision | The Team Leader gets a suggestion and decides |

Claude applies the label when it is connected; otherwise fixed rules do. An uncertain label is marked for review.

### From a message to the action plan

- The task links to its message, and the message to its task. The link appears only for a person who may read that message.
- Without a date the task is under **Action plans → No due date**, together with open pieces and planned entries that have none.
- **Add task** makes a task for a client. The row menu assigns an owner and sets the due date.
- An active client with nothing planned for next month gets a warning. Content counts by its due date, or by its publish date when it has no due date.

### Approvals and revisions in a message

**A message never moves a piece by itself.** The portal suggests a step, names the likely piece and says why. A person then chooses. Only the client's own Team Leader can record an approval or a request for changes:

| Choice | Effect |
|---|---|
| Record approval | The piece is approved |
| Request revisions | The piece goes back to the writer, with a note |
| Ask the client | An email is written for the outbox, with the usual approval |
| Dismiss | Nothing changes |
| Another label or piece | A new suggestion |

- “Looks good, but…” is never suggested as an approval, also when Claude says so.
- If several pieces could be meant, the person has to choose. Nothing is preselected.
- If the piece changed since the message arrived, the portal says so and asks again.
- Each decision is stored once: message, suggestion, first label, decision, person, time, piece, and stage before and after.
- A client who presses **Approve** or **Request revisions** in the portal still acts at once.

## Sales

Lead statuses: Queued, Proposal ready, Sent, Opened, Replied, Meeting, Won, Lost.

1. Add a lead or import a CSV or Excel file. The import shows a preview.
   Every email address needs a source: who adds or changes it says where it came from, and the date and person are kept. An import asks once for the whole file. An address without a source is "unknown" and gets no first email or follow-up until a person confirms it. Their own message can still be answered.
   Add, edit, import, search, Upwork and former clients use the same checks (`LeadChecks`). Someone who unsubscribed, bounced or is blocked is always refused. The same email address shows the existing lead, and an Admin may go on with a reason. A company that looks like a current client needs an Admin with a reason; Sales is told only that. Archived clients are allowed. An import lists every refused row with its reason and adds the others.
2. Prepare the proposal page. It is private until someone shares it. The first time it is opened, its owner is told.
   Email addresses on websites are not saved (`PORTAL_COLLECT_WEBSITE_EMAILS`, off). A person enters or imports them. Contact pages are kept.
3. Outreach is planned within the limits: 45 a day (40 to 50 can be chosen, a warm-up may start lower), between 07:30 and 21:00, 3 to 30 minutes apart. A lead never gets the same step twice. A first email sent by hand follows the same hours and limit. An answer to someone who wrote to us goes at once.
   **Pause sending** holds every planned email. **Resume sending** gives them new times from that moment, so they never leave all at once.
   **Review before sending** is on by default; only an Admin switches it off. A person reads the email and its proposal page together and approves them. The approval keeps who, when and the exact text, and makes the page visible. If the email or the page changes before it leaves, it goes back to the list and needs a new approval. This also holds for automatic emails, follow-ups and a first email sent by hand. Who may change the schedule may approve, also their own text. The database refuses an email without a fitting approval.
4. Up to four follow-ups can run, by default on days 0, 3, 7 and 14, and stay in the same conversation. They run only if the workspace switched them on, and stop at a reply, an unsubscribe, a bounce, or when the lead is won or lost.
5. An unsubscribe or a bounce stops all outreach to that address. Addresses and domains of clients are refused, because client email must go through the outbox.
6. Live outreach is refused until the postal address of the sender is set.
7. **Convert to client** creates the client once. Sales does not see or set commercial terms.

## Invoices

Client invoices go Draft → Issued → Paid. A draft or issued invoice can be voided.

- Issuing and voiding an invoice, and approving a writer invoice, need `money.payments.approve`. Admins do not have it by default. An Admin can record that a client has paid.
- Issuing fixes the exchange rate of that week. If no rate is stored for the week, the invoice cannot be issued.
- Next month's drafts are made by themselves, one per retainer client and without duplicates. **Draft next month** does the same by hand. They are never issued or sent by themselves.
- Reminders are drafted 7, 14 and 21 days after the due date. They wait in the outbox like any other client email.

Writer invoices: the portal calculates pay from pieces the client approved that month. An uploaded invoice is **Matched** or marked **Check**. A difference can only be approved with a note. All matching invoices can be approved in one step. The approver can also mark it **Queried**.

## Clients and people

- **Survey:** at most one per client every six months, answered once. It is proposed by itself and opens after the Team Leader releases it.
- **Keyword reports:** weekly below $1,500 a month, daily above $4,000, and daily with a weekly summary in between. Each one is a draft in the outbox.
- **Training:** a quiz is passed at 80%. Answers are checked on the server and are not sent to the browser.
- **Policies:** a version from an Admin waits for a Super Admin, who approves that exact text. A new version asks everyone in its audience to confirm it again.
- **Quality of writers:** the portal compares the average score of 90 days with the 90 days before, names a next step and prepares the text of framework 09. A person changes it, sends it and marks it as sent. Release texts are for Admins. The writer never sees this section.
- **Writer of the month:** score, output, punctuality and results count the same. The portal proposes from the figures of a finished month, an Admin confirms.
- **Hours:** people log hours on tasks and change only their own. Totals are by client, category, person and month, without amounts.
- **Notifications for clients:** a piece to review, a piece that went live, a survey, a shared document and an answered request.
- **Client logins:** stored encrypted. Showing one is a separate permission and is logged.

## Signing in

- **New staff** get a one-time link to choose a password. It lasts three days. Nobody sends a password.
- **Staff:** email and password. Super Admins and Admins also need an authenticator code. For others it is optional.
- **Google:** only for accounts that already exist and belong to the configured domain. It never creates an account.
- **Clients:** password or a one-time email link. The link lasts 15 minutes and only works for accounts whose every membership is Client.
