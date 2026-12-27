# Portal 2027: integration status

Status on 27 December 2026. **No outside account was used.** “Tested” means automated tests with invented answers. What each one still needs is in the [external blocker checklist](external-blocker-checklist.md), and how to connect it in [external-credentials-checklist.md](external-credentials-checklist.md).

| Service | In the portal | Tested | With a real account |
|---|---|---|---|
| Claude | Briefs, drafts, scores, message suggestions, proposals, reports, Ask Bough | PASS | NOT RUN |
| Client and prospect email | One class sends everything, by mail account or Gmail. It simulates by default | PASS | NOT RUN |
| Google sign-in | Known staff of one domain | PASS | NOT RUN |
| Gmail | Reads new mail every minute, sends approved email, notices bounces. Warns if another account than the shared mailbox is connected | PASS | NOT RUN |
| Google Docs and Drive | Briefs and drafts as documents | PASS | NOT RUN |
| Google Sheets | Tracker and calendar follow each other every 15 minutes, with type and words | PASS | NOT RUN |
| Analytics, Search Console | Daily figures for each client and page | PASS | NOT RUN |
| Business Profile | Reviews | PASS | NOT RUN |
| Google Places | Lead finder | PASS | NOT RUN |
| Semrush | Own rankings, up to 10 competitors, gaps, traffic, proposals, monthly unit limit, Position Tracking and monthly snapshots. Super Admins enter the key under Connections; `.env` still works | PASS | NOT RUN |
| Xero | Drafts of invoices and bills; payments, credit notes, ledger and weekly rates read back | PASS | NOT RUN |
| WhatsApp | Messages, photos, documents and voice notes in; approved replies and files out | PASS | NOT RUN |
| WordPress | Approved pieces as drafts: articles as posts, landing pages as pages | PASS | NOT RUN |
| Slack | Copies of notifications to one channel. Super Admins enter the address under Connections | PASS | NOT RUN |
| Websites and feeds | News, website reviews, contact pages. Saving email addresses is off | PASS | NOT RUN |
| European Central Bank | Weekly exchange rates, off by default | PASS | NOT RUN. The public file was opened once and has the expected form |
| Upwork | Job search, drafts, confirmed sending. Super Admin only, unchanged | PASS | NOT RUN |
| Upwork rooms, results, contracts | Reading only, behind three locks, all closed. Messages are shown on request and never stored | PASS | NOT RUN. Needs your decision and Upwork's permission |
| S3 | Private files | PASS, with a stand-in | NOT RUN |

Super Admins see the same list, with the present state, under **Admin → Operations**.

## Rules every connection follows

- The account belongs to one workspace. Clients of another workspace never reach data through it.
- Keys and tokens are stored encrypted and never leave the server.
- Nothing is sent, published or paid by itself. Invoices and website posts are only ever drafts.
- A staging copy cannot change anything outside (`PORTAL_LIVE_SERVICES`).
- If a service fails, the reason is shown and the work can be done by hand.
- Repeated messages and repeated clicks do not create anything twice.

## Settings in `.env`

| Key | Default | Meaning |
|---|---|---|
| `PORTAL_OUTBOUND_MAIL` | `dry_run` | `mail` sends through the mail account, `gmail` through the connected Google account |
| `PORTAL_SENDER_NAME`, `PORTAL_SENDER_ADDRESS` | `Bough Digital`, empty | Sender and postal address. Live outreach is refused without the address |
| `PORTAL_GOOGLE_ACCOUNT` | the shared mailbox | The portal warns if another Google account is connected |
| `PORTAL_LIVE_SERVICES` | `true` | `false`: nothing is changed in outside services |
| `PORTAL_FX_SOURCE` | empty | `ecb` reads exchange rates |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_WORKSPACE_DOMAIN` | empty | Google sign-in |
| `SEMRUSH_API_KEY`, `SEMRUSH_DATABASE`, `SEMRUSH_MONTHLY_UNITS` | empty, `au`, `100000` | Semrush, its country and the most units a month. Used when nothing is entered under Connections |
| `PORTAL_SLACK_WEBHOOK_URL` | empty | Slack channel for copies, when nothing is entered under Connections |
| `UPWORK_READ_MESSAGES`, `UPWORK_READ_OUTCOMES`, `UPWORK_READ_CONTRACTS`, `UPWORK_AUTOMATIC_CHECKING` | `false` | Reading after a proposal was sent, and regular job checks. Leave them off until you decided and Upwork allowed it |
| `PORTAL_GOOGLE_SCOPES`, `PORTAL_XERO_SCOPES`, `PORTAL_WHATSAPP_VERSION` | set | Only if a provider asks for other values |

All other keys are entered in the portal.

## Claude

Every call goes through `AiService`, which uses the prompt from the database and stores the prompt version, model, tokens, cost, client and person in `ai_runs`. The house style is added to every portal prompt, and the client's guidelines where a text is written for a client. Bough's own prompts for scoring, self-check and articles start from the files in `resources/prompts`. A Super Admin edits the prompts under **Admin → Operations**. An edited prompt loses its verified mark until someone checks it again.
