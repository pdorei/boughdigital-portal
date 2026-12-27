# Portal 2027: browser test report

Run on 27 December 2026 in headless Chrome against the test database `boughdigital_testing`, with made-up accounts and data. The test accounts were removed afterwards.

Everything ran as it would on a server: Nginx, PHP-FPM, PostgreSQL with row-level security and the restricted role, Redis, Horizon, Reverb and the collaboration server. A small local program answered in place of Claude. No outside service was contacted, and email was only simulated.

**433 checks in Chrome, none failed.** Buttons were really clicked and forms filled in. A step counts only when its result was found in the database, on the page or on another person's screen. Refusals were checked by calling the address directly.

| Check | Result |
|---|---|
| One story through all seven roles, from a new workspace to a published piece and paid invoice | PASS, 80 of 80 |
| Single workflows | PASS, 99 of 99 |
| Planning by Claude, delivery choice, release by the Team Leader only, policy approval, invitations, invoice PDF, every menu link of every role | PASS, 37 of 37 |
| Functions of the final phase, and 18 new or changed pages at 1920, 1440, 1280, 1024, 768, 390 and 360 pixels | PASS, 97 of 97 |
| Calendar, content types, costs, gap analysis, document types | PASS, 44 of 44 |
| Message decisions, connections, integrations, uploads to a site | PASS, 24 of 24 |
| Live updates in five browsers at once | PASS, 24 of 24 |
| Two people writing in one piece | PASS, 28 of 28 |
| 126 page and role combinations at 8 widths, down to 360 pixels | PASS |
| Other browsers, 43 checks each | PASS, 258 of 258 |
| The real Safari, the installed Firefox, real phones and tablets | NOT RUN |
| Screen reader | NOT RUN |
| Anything that contacts an outside service | NOT RUN |

A page passed the width check when it had no browser error, no failed request and no sideways scrolling.

## What went wrong before the final run

| Problem | Cause | Now |
|---|---|---|
| “502 Bad Gateway” now and then | Three test browsers of earlier, stopped runs were still open. They reconnected about 200 times in one second whenever the test server started. Not the portal | They are closed before and after every run. The final run had no 502 |
| A PHP process crashed on some starts | On this Mac, the PostgreSQL library asks macOS for Kerberos settings in a freshly started PHP process. `PGGSSENCMODE=disable` avoids it. Two older crashes were inside PHP itself | No crash since the setting. Watch the PHP-FPM log on staging |
| Six steps of the test scripts failed | The scripts were wrong: they waited too short, skipped the confirmation of a brief, or expected a page that a Team Leader may not open | Corrected. No check was removed |

## Other browsers

| Browser | What it really is |
|---|---|
| Chrome | The installed browser |
| Firefox 162 | A test build, not the installed one |
| WebKit 27.2 | The engine of Safari in a test build. **Not Safari itself** |
| iPhone 15, iPad | Imitated with WebKit |
| Pixel 7 | Imitated with Chrome |

Result: **PASS, 258 of 258**. Checked in each: sign-in, two-factor, switching workspaces, layout, forms, live updates, upload and download, a refused client, writing together, client approval, and reduced motion.

To test by hand, go through the story below in Safari and on one iPhone and one Android phone: sign-in, writing together, upload and approval first.

## Screenshots

All names and figures are invented.

| | |
|---|---|
| Team Leader home, with waiting work | ![Team Leader home](images/2027/team-leader-home.png) |
| Client emails waiting for approval | ![Outbox](images/2027/outbox.png) |
| Two people writing in one piece | ![Two people writing in one piece](images/2027/writing-together.png) |
| A client reads and approves a piece | ![Client approval](images/2027/client-approval.png) |
| Client list with figures | ![Client list](images/2027/clients.png) |
| Lead board | ![Lead board](images/2027/sales-board.png) |
| Printable invoice | ![Invoice](images/2027/invoice.png) |
| Upload queue | ![Upload queue](images/2027/upload-queue.png) |
| Client dashboard | ![Client dashboard](images/2027/client-dashboard.png) |
| Client dashboard on a phone | ![Client dashboard on a phone](images/2027/client-dashboard-phone.png) |

## Checks that ran

Each line passed.

### The story (80)

- Super Admin creates a workspace without an Admin
- And an account for every workspace role
- And another Super Admin, without memberships
- New Admin lands on the set-up page
- And Admin cannot open anything else
- New Super Admin lands on the set-up page
- And Super Admin cannot open anything else
- Nor call the API
- Both get in after scanning the code
- The secret is stored encrypted
- Roles without a mandatory second step sign straight in
- Someone with two workspaces chooses one
- And switches between them
- Nobody opens a workspace they are not in
- Admin creates a client and names its Team Leader
- The Admin reaches it without a grant
- Others do not reach it before they are given access
- Admin gives four people access
- And they reach it
- A writer cannot become Team Leader
- Admin gives the writer a task; it appears without a reload
- And the bell counts it
- The writer changes its status
- People outside the task are refused
- Team Leader plans a piece and starts it for the writer
- An empty brief is not accepted as ready
- One click writes the brief in the queue
- The writer finds it under Pieces
- Both write in it at the same time and both texts are saved
- Submitted, scored by the queue and handed to the Team Leader
- The AI call is on record for this client
- The writer cannot approve or send it on
- Team Leader scores it and sends it to the client
- The email to the client waits
- Admin cannot approve it
- Owner cannot approve it
- Writer cannot approve it
- Sales cannot approve it
- Nor send it unapproved
- The Team Leader approves it; sending is simulated
- The client reads the text and no internal note
- The client asks for a change
- And approves the new version
- Sales cannot publish
- VA records where it went live
- The piece downloads as a Word file
- Sales adds a lead; the queue writes its proposal
- Others cannot read leads
- Sales sees no client, money or delivery data
- Admin drafts an invoice
- But cannot issue it
- Super Admin issues it
- The writer hands in an invoice
- And cannot approve it
- Super Admin approves it
- Nobody else sees invoices
- Someone with the client downloads the private file
- Others are refused
- Someone signed out gets the sign-in page, not the file
- The file has no public address
- The same number in another workspace finds nothing
- A program file is refused
- Without a context the portal login sees no rows
- A workspace context sees only that workspace
- A member sees only granted clients
- And nothing in a workspace they do not belong to
- Money is invisible to a writer in the database too
- Writing into another workspace is refused
- The login cannot switch the protection off
- And is no superuser
- The portal really uses that login
- No job failed
- Owner: no unexpected browser errors
- Admin: no unexpected browser errors
- Super: no unexpected browser errors
- Sales: no unexpected browser errors
- Team_leader: no unexpected browser errors
- Writer: no unexpected browser errors
- Va: no unexpected browser errors
- Client: no unexpected browser errors

### Single workflows (99)

- Client list shows figures and totals
- Wrong set-up code refused
- Client sends a request
- Two-factor turned on, recovery codes shown once
- Admin saves an invoice draft
- GST added: $991.10
- Admin without payment approval is not offered Issue
- Sales: lead added
- Sign-in stops at the code
- No page opens before the code
- Client answers the survey
- Duplicate lead refused in the form
- Follow-up needs a contact or goes to the outbox
- A recovery code signs in
- Client sees only shared documents
- Archived client joins the proposal queue
- Import previews, then adds only the new row
- Board shows a column for each status
- Ask Bough answers from records or says it is unavailable
- It is listed under Sales, Proposals
- Client blocked from sales
- Client blocked from inbox
- The same recovery code fails the second time
- Client blocked from accounting
- Client blocked from writers
- Client blocked from uploads
- Client blocked from tasks
- Client blocked from documents
- Next month drafts
- Owner issues it and records the payment
- Client blocked from team
- Client blocked from action-plans
- Client gets the read-only directory page only
- Proposal queued; blocked or ready without Claude is explained
- Client blocked from editor/1169
- Client api blocked clients/93000/profile
- Chart reads out by keyboard
- Printable invoice opens
- Invoice fits a phone
- Client api blocked delivery/articles/1169
- Client api blocked inbox
- Client api blocked outbox
- Client api blocked reporting/agency
- Client api blocked money/invoices
- Client api blocked people/writers
- Client api blocked documents
- Lead becomes a client; sales sees no terms
- Client cannot open a client not granted
- Other workspace blocked
- Lead finder dry run
- Sales blocked from accounting
- Sales blocked from clients
- Sales blocked from action-plans
- Document type added, then approved
- Sales blocked from writers
- Sales blocked from performance
- Sales api blocked money/invoices
- Sales api blocked clients/93000/profile
- Sales api blocked delivery/plan
- Sales api blocked reporting/agency
- Sales console clean
- Writer uploads an invoice
- AI draft of a training module opens for checking
- A difference cannot be approved without a note
- Approved with a note
- Dashboard compares two writers without a reload
- Home page lists waiting work and opens it
- Reply waits in the outbox
- VA sees no money in the client list
- Admin console clean (book)
- Va console clean (book)
- Contact added; login shown only after confirming
- Positions imported; quick win listed
- Team leader blocked from accounting
- Team leader blocked from sales
- Team leader blocked from an unassigned client
- Team leader payload has the offer and no price or margin
- Terms saved
- Client form saves the new fields and keeps the Team Leader
- A document an Admin shares waits for the Team Leader
- Writer passes the quiz on the second try
- Calendar entry opens in the editor
- Admin console clean (money)
- Owner console clean (money)
- Writer console clean (money)
- Writer confirms a policy
- Writer blocked from accounting
- Writer blocked from inbox
- Writer blocked from sales
- Writer blocked from writers
- Writer blocked from uploads
- Notifications marked as read
- Escape closes the panel and returns focus
- Prompt verified, edited to version 2, needs checking again
- Exchange rate saved
- Client console clean (2)
- Team leader console clean (2)
- Writer console clean (2)
- Owner console clean (2)

### Added in the phase before (37)

- A full month is refused before Claude is asked
- Claude proposes a plan from the client keywords
- Nothing is in the calendar before it is accepted
- The chosen pieces are added, the unticked one is not
- Team Leader delivers an approved piece
- And its email waits for approval
- An Admin is not offered sending to the client or scoring
- Nor may an Admin approve its email
- An Admin sends a policy for approval
- Staff do not see it yet
- After the Super Admin approves it, staff see it
- A wrong password makes no token
- The token is shown once
- Claude can use it
- And only in this workspace
- A revoked token stops working
- Someone without a password is invited
- An invoice downloads as a PDF
- Writer: its address is one address
- Writer: clicking it opens a page
- Team_leader: its address is one address
- Team_leader: clicking it opens a page
- The board fits a phone
- Owner: all 24 menu links open
- Admin: all 24 menu links open
- Sales: all 7 menu links open
- Team_leader: all 17 menu links open
- Writer: all 12 menu links open
- Va: all 9 menu links open
- Client: all 7 menu links open
- Team_leader: no unexpected browser errors
- Admin: no unexpected browser errors
- Writer: no unexpected browser errors
- Owner: no unexpected browser errors
- Sales: no unexpected browser errors
- Va: no unexpected browser errors
- Client: no unexpected browser errors

### The final phase (97)

- Upwork reads are off and say why
- Automatic checking cannot be switched on
- A writer never sees the staff-only next step
- Owner sees the Claude call log (SECTION-16)
- A message is prepared and kept, not sent
- Text preview fills in an example
- Internal note kept
- Semrush and Slack are on Connections
- Test email is only simulated
- Weak pieces list explains its limit
- Notification choices save button is usable
- A whole domain is blocked
- A Team Leader sees no cost or return
- Warm-up is on
- Results download as CSV
- Hours logged on a task
- A client may be named
- And stays so after a reload
- A lead email starts from a text
- The email check answers
- A list is imported and its columns remembered
- New MCP choices are listed
- Review checklist is set without code
- Admin sees cost and return per piece
- Scored work can be searched
- A coloured work category
- Writers are ranked by four parts
- Calendar as Excel
- Calendar as CSV
- Internal background is saved
- Admin: no unexpected browser errors
- Team_leader: no unexpected browser errors
- Owner: no unexpected browser errors
- Writer: no unexpected browser errors
- Scores panel opens
- A crawl is read and its problems are listed
- A problem becomes a task
- A report is saved as PDF
- The client cannot see it before release
- Technical SEO audit as Word
- Strategy draft is written in parts and opens
- Strategy saved as document
- Questionnaire answered and made a document
- A client sends a file when the switch is on
- The client can answer, and does not read words of our team
- Staff see the file of the client
- 18 new or changed pages fit at 7 widths
- A prospect and its link are recorded
- The list is filtered by links given
- A VA reads the list without buttons to change it
- A live piece goes on a proposal page
- Costs can be added to a piece
- Writer of the month is confirmed by a person
- Admin: no unexpected browser errors
- Team_leader: no unexpected browser errors
- Owner: no unexpected browser errors
- Client: no unexpected browser errors
- Va: no unexpected browser errors
- Lead saved with its contact form
- Table shows industry and owner
- Overview names what waits
- Booking link and limits saved
- Follow-up texts can be read and edited
- Planned work without a piece offers Plan content
- Assign panel ranks writers with a reason
- One client: words, deadlines, satisfaction
- Generate brief in a calendar row fills the brief
- Brief shows information gain
- Generate draft puts the text in the piece
- An Admin adds a content type
- It can be chosen for new work
- Services, roles, defaults and prompts can be read
- But an Admin is offered no change there
- Billing owner and review link stay saved
- Old addresses lead to real pages
- List shows address and waiting time
- Filter by person
- Message handed to someone else
- Approved from the home page
- Price for one content type
- Clients filtered by billing
- Writer drawer: contact, scores, areas to improve
- A Team Leader sees no pay rate history of others there
- Best writer finder answers
- Writer sees own scores by month
- A source is removed and its updates stay
- Client chooses a keyword to follow
- Client sees planned pieces without scores (NEW-DEL-05, 06)
- Phone and working details saved
- Agency figures are in AUD
- Proposal state is explained without Semrush
- Sales: no unexpected browser errors
- Admin: no unexpected browser errors
- Team_leader: no unexpected browser errors
- Writer: no unexpected browser errors
- Client: no unexpected browser errors
- Owner: no unexpected browser errors

### Calendar, costs and documents (44)

- Content types page lists types
- Client blocked from calendar
- VA blocked from calendar
- Client blocked from content-types
- VA blocked from content-types
- Client blocked from accounting?tab=costs
- VA blocked from accounting?tab=costs
- Client API blocked money/costs
- Client API blocked money/rates
- Client API blocked delivery/clients/93000/calendar
- Client API blocked delivery/clients/93000/research
- Client API blocked people/policies
- Gap analysis opens from its address and lists competitors
- Cost saved and listed
- Monthly traffic imported
- Team leader sees no return or cost
- Choosing a heading finds it in the text
- Cost deleted after confirming
- Self-check answers and leaves the text alone
- Proposal says what it could not find
- Sales blocked from calendar
- Sales blocked from content-types
- Exchange rates tab opens
- Writer blocked from calendar
- Plan is shown before anything is saved
- Writer blocked from content-types
- Writer blocked from accounting?tab=costs
- Planned pieces sit under their month
- Saving adds the pieces
- A policy may be a file only, and waits for approval
- Its file downloads
- Clients are not offered notification copies
- A source that cannot be read says why
- Document drafted, read, then saved: Personas
- A client without invoices gets an explanation, not an error
- Return on content: 6 enquiries at $250 against $1,000
- Email copies switched on
- A client cannot download the staff policy
- Admin console clean
- Writer console clean
- Sales console clean
- Client console clean
- Team_leader console clean
- Va console clean

### Messages and connections (24)

- Dashboard counts clients without a Team Leader
- Message is saved
- Writer cannot open connections
- Writer cannot decide a message
- Client cannot open connections
- Client cannot decide a message
- The piece did not move by itself
- A wrong category from the AI offers no approval
- WordPress is ready for uploads
- It says nothing changes until a person decides
- Connecting is closed until the keys are saved
- Missing values are named
- The secret never comes back
- Now it can be connected
- A tracker is not called connected before it was read
- Application password stays on the server
- After confirming, the piece is approved
- Who decided is shown
- No gap search without Semrush
- Admin console clean
- Writer console clean
- Team_leader console clean
- Owner console clean
- Client console clean

### Live updates (24)

- Admin creates a task
- Team leader sees the new task without reloading (765 ms)
- Writer submits a piece
- The check runs in Horizon and the team leader's bell rises (1089 ms)
- Stage is Team Leader edit
- A piece goes to the client
- The client's home page shows it (586 ms)
- A new email appears in the open outbox
- Team leader approves
- The approval appears live
- Writer may listen to delivery
- Writer is refused private-workspace.W.outbox
- Client is refused private-workspace.W.delivery
- Client is refused private-workspace.W.client.93005
- Sales is refused private-workspace.W.tasks
- Writer is refused private-user.3837
- Admin is refused private-platform.upwork
- A forged signature is refused by the server
- Server healthy
- No page errors for admin
- No page errors for team leader
- No page errors for writer
- No page errors for client
- No page errors for sales

### Writing together (28)

- Both see who else is here
- Opening changes nothing
- Two people type at the same time and see each other
- The other cursor is shown with its name
- Both texts are in the database
- The title is shared
- A heading is shared and stored as text
- Typing during an outage is merged once, with nothing doubled
- A comment keeps its passage and finds it again
- Restore works while open
- A restored version appears in open editors
- And stays
- Sales gets no ticket
- Client gets no ticket
- No ticket at all is refused while the piece is open
- A made-up ticket is refused
- A ticket opens only its own piece
- A real ticket works in the same way
- The save address refuses callers without the secret
- Text typed just before submitting is in the submitted piece
- Typing in the first moment after a step is saved
- The writer can only read now
- The team leader can still edit
- The writer watches the edit live
- Someone who loses the client is put out and sees nothing new
- And cannot come back
- Signing out in another tab ends the open editor
- Without the server one person can still edit and save
