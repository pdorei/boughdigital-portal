# Portal 2027: roles and permissions

Read from the local database on 27 December 2026. How the permission system works is in [global-permissions.md](global-permissions.md).

A permission allows an action. It never widens which records a person can reach: client access, ownership and the delivery stage are checked separately on every request.

## Totals

| | Admin | Sales | Team Leader | Writer | VA | Client |
|---|---|---|---|---|---|---|
| Grants that existed before and were kept | 50 | 0 | 34 | 16 | 16 | 1 |
| Grants added for 2027 | 58 | 20 | 26 | 10 | 8 | 12 |

- 76 permissions are new. 56 existed before.
- 117 grants existed before. None was removed or changed. 134 grants were added, so the table now has 251 rows. The newest lets clients upload documents (`portal.documents.upload`), where the agency switched that on for the client.
- Super Admin holds every permission in code and has no rows in the table.

## Limits that no permission can change

| Role | Records it can reach | Always denied |
|---|---|---|
| Super Admin | Every workspace and client. The only role that can open `/admin` and Upwork. | Approving a client email. Only the client’s own Team Leader can |
| Admin | Every client in the workspace, without client grants | `/admin`, Upwork, prompts, exchange rates, approving a client email |
| Sales | All leads in the workspace; only inbox messages assigned to them | Clients, delivery, client money, writer pay, team, Upwork |
| Team Leader | Clients granted to them | Client price, margin, invoices, revenue, client logins, other Team Leaders’ clients |
| Writer | Granted clients; only pieces and tasks assigned to them; own pay and profile | Client contacts, prices, other writers, inbox, moving a piece past “submitted” |
| VA | Granted clients, assigned tasks and the upload queue | Prices, inbox, briefs, approvals |
| Client | Granted clients, in the client portal only | Every staff page. Scores, internal comments, costs and unfinished text are never sent. Writer names are sent only if switched on for that client |

Upwork is not in this permission list on purpose. It cannot be granted to a workspace role.

## Off until a Super Admin turns it on

| Permission | Can be given to | Why it is off |
|---|---|---|
| `money.payments.approve` | Admin | The brief says Admins cannot approve payments unless granted |
| `people.training.manage` | Team Leader | Admins manage training by default |
| `sales.leads.view` | Team Leader | The brief hides the sales pipeline unless switched on |

Turn these on under **Admin → Roles & Permissions**. A change applies to everyone with that role, in every workspace.

## Permissions added for 2027

“Yes” is granted now. “Off” can be granted but is not. “—” cannot be granted to that role.

| Permission | Admin | Sales | Team Leader | Writer | VA | Client |
|---|---|---|---|---|---|---|
| `sales.leads.view` | Yes | Yes | Off | — | — | — |
| `sales.leads.create` | Yes | Yes | — | — | — | — |
| `sales.leads.update` | Yes | Yes | — | — | — | — |
| `sales.leads.delete` | Yes | — | — | — | — | — |
| `sales.leads.import` | Yes | Yes | — | — | — | — |
| `sales.leads.convert` | Yes | Yes | — | — | — | — |
| `sales.types.view` | Yes | Yes | — | — | — | — |
| `sales.types.manage` | Yes | — | — | — | — | — |
| `sales.proposals.view` | Yes | Yes | — | — | — | — |
| `sales.proposals.create` | Yes | Yes | — | — | — | — |
| `sales.proposals.update` | Yes | Yes | — | — | — | — |
| `sales.schedule.view` | Yes | Yes | — | — | — | — |
| `sales.schedule.update` | Yes | Yes | — | — | — | — |
| `sales.finder.view` | Yes | Yes | — | — | — | — |
| `sales.finder.run` | Yes | Yes | — | — | — | — |
| `inbox.messages.view` | Yes | Yes | Yes | — | — | — |
| `inbox.messages.create` | Yes | Yes | Yes | — | — | — |
| `inbox.messages.reply` | Yes | Yes | Yes | — | — | — |
| `inbox.messages.reassign` | Yes | Yes | Yes | — | — | — |
| `inbox.outbox.view` | Yes | — | Yes | — | — | — |
| `inbox.outbox.create` | Yes | — | Yes | — | — | — |
| `inbox.outbox.approve` | — | — | Yes | — | — | — |
| `commercial.terms.view` | Yes | — | — | — | — | — |
| `commercial.terms.update` | Yes | — | — | — | — | — |
| `commercial.offers.view` | Yes | — | Yes | — | — | — |
| `commercial.access.view` | Yes | — | Yes | — | — | — |
| `commercial.access.reveal` | Yes | — | — | — | — | — |
| `commercial.access.update` | Yes | — | — | — | — | — |
| `delivery.workflow.view` | Yes | — | Yes | Yes | Yes | — |
| `delivery.workflow.manage` | Yes | — | Yes | — | — | — |
| `delivery.comments.view` | Yes | — | Yes | Yes | Yes | — |
| `delivery.comments.create` | Yes | — | Yes | Yes | Yes | — |
| `delivery.uploads.view` | Yes | — | Yes | — | Yes | — |
| `delivery.uploads.record` | Yes | — | Yes | — | Yes | — |
| `delivery.action_plans.view` | Yes | — | Yes | — | — | — |
| `people.writers.view` | Yes | — | Yes | — | — | — |
| `people.writers.update` | Yes | — | — | — | — | — |
| `people.profile.view` | — | — | — | Yes | — | — |
| `people.profile.update` | — | — | — | Yes | — | — |
| `people.training.view` | Yes | Yes | Yes | Yes | Yes | — |
| `people.training.manage` | Yes | — | Off | — | — | — |
| `people.policies.view` | Yes | Yes | Yes | Yes | Yes | — |
| `people.policies.manage` | Yes | — | — | — | — | — |
| `people.updates.view` | Yes | Yes | Yes | Yes | Yes | — |
| `people.updates.manage` | Yes | — | Yes | — | — | — |
| `money.invoices.view` | Yes | — | — | — | — | — |
| `money.invoices.create` | Yes | — | — | — | — | — |
| `money.invoices.update` | Yes | — | — | — | — | — |
| `money.invoices.remind` | Yes | — | — | — | — | — |
| `money.writer_invoices.view` | Yes | — | — | — | — | — |
| `money.writer_invoices.review` | Yes | — | — | — | — | — |
| `money.payments.view` | Yes | — | — | — | — | — |
| `money.payments.approve` | Off | — | — | — | — | — |
| `money.revenue.view` | Yes | — | — | — | — | — |
| `money.own_pay.view` | — | — | — | Yes | — | — |
| `money.own_pay.submit` | — | — | — | Yes | — | — |
| `reporting.agency.view` | Yes | — | — | — | — | — |
| `reporting.performance.view` | Yes | — | Yes | — | — | — |
| `reporting.performance.update` | Yes | — | Yes | — | — | — |
| `reporting.satisfaction.view` | Yes | — | Yes | — | — | — |
| `reporting.satisfaction.update` | Yes | — | — | — | — | — |
| `reporting.surveys.view` | Yes | — | Yes | — | — | — |
| `reporting.surveys.send` | Yes | — | Yes | — | — | — |
| `reporting.ai_costs.view` | Yes | — | — | — | — | — |
| `portal.overview.view` | — | — | — | — | — | Yes |
| `portal.content.view` | — | — | — | — | — | Yes |
| `portal.content.approve` | — | — | — | — | — | Yes |
| `portal.action_plan.view` | — | — | — | — | — | Yes |
| `portal.requests.view` | — | — | — | — | — | Yes |
| `portal.requests.create` | — | — | — | — | — | Yes |
| `portal.ask.view` | — | — | — | — | — | Yes |
| `portal.surveys.view` | — | — | — | — | — | Yes |
| `portal.surveys.respond` | — | — | — | — | — | Yes |
| `portal.reports.view` | — | — | — | — | — | Yes |
| `portal.keywords.update` | — | — | — | — | — | Yes |

## Permissions that existed before

“Fixed” is enforced in code and cannot be switched off, so that an Admin cannot be locked out of their own team.

| Permission | Admin | Sales | Team Leader | Writer | VA | Client |
|---|---|---|---|---|---|---|
| `workspace.directory.view` | — | — | — | — | — | Yes |
| `workspace.clients.view` | Yes | — | Yes | Yes | Yes | — |
| `workspace.clients.create` | Yes | — | — | — | — | — |
| `workspace.clients.update` | Yes | — | — | — | — | — |
| `workspace.clients.delete` | Yes | — | — | — | — | — |
| `workspace.members.view` | Fixed | — | — | — | — | — |
| `workspace.members.add` | Fixed | — | — | — | — | — |
| `workspace.members.update` | Fixed | — | — | — | — | — |
| `workspace.members.deactivate` | Fixed | — | — | — | — | — |
| `workspace.members.remove` | Fixed | — | — | — | — | — |
| `workspace.settings.view` | Yes | — | Yes | Yes | Yes | — |
| `workspace.settings.update` | Yes | — | — | — | — | — |
| `workspace.activity.view` | Yes | — | — | — | — | — |
| `operations.client_activity.view` | Yes | — | Yes | Yes | Yes | — |
| `operations.tasks.view` | Yes | — | Yes | Yes | Yes | — |
| `operations.tasks.create` | Yes | — | Yes | — | — | — |
| `operations.tasks.update` | Yes | — | Yes | — | — | — |
| `operations.tasks.delete` | Yes | — | — | — | — | — |
| `operations.tasks.change_status` | Yes | — | Yes | Yes | Yes | — |
| `operations.documents.view` | Yes | — | Yes | Yes | Yes | — |
| `operations.documents.upload` | Yes | — | Yes | — | — | — |
| `operations.documents.link` | Yes | — | Yes | — | — | — |
| `operations.documents.download` | Yes | — | Yes | Yes | Yes | — |
| `operations.documents.update` | Yes | — | Yes | — | — | — |
| `operations.documents.delete` | Yes | — | — | — | — | — |
| `operations.competitors.view` | Yes | — | Yes | Yes | Yes | — |
| `operations.competitors.create` | Yes | — | Yes | — | — | — |
| `operations.competitors.update` | Yes | — | Yes | — | — | — |
| `operations.competitors.delete` | Yes | — | — | — | — | — |
| `operations.ai_config.view` | Yes | — | Yes | Yes | Yes | — |
| `operations.ai_config.update` | Yes | — | Yes | — | — | — |
| `operations.ai_config.delete` | Yes | — | — | — | — | — |
| `operations.integrations.view` | Yes | — | Yes | Yes | Yes | — |
| `operations.integrations.create` | Yes | — | — | — | — | — |
| `operations.integrations.update` | Yes | — | — | — | — | — |
| `operations.integrations.delete` | Yes | — | — | — | — | — |
| `operations.integrations.disconnect` | Yes | — | — | — | — | — |
| `delivery.pillars.view` | Yes | — | Yes | Yes | Yes | — |
| `delivery.pillars.create` | Yes | — | Yes | — | — | — |
| `delivery.pillars.update` | Yes | — | Yes | — | — | — |
| `delivery.pillars.delete` | Yes | — | — | — | — | — |
| `delivery.calendar.view` | Yes | — | Yes | Yes | Yes | — |
| `delivery.calendar.create` | Yes | — | Yes | — | — | — |
| `delivery.calendar.update` | Yes | — | Yes | — | — | — |
| `delivery.calendar.delete` | Yes | — | — | — | — | — |
| `delivery.articles.view` | Yes | — | Yes | Yes | Yes | — |
| `delivery.articles.create` | Yes | — | Yes | — | — | — |
| `delivery.articles.edit` | Yes | — | Yes | Yes | Yes | — |
| `delivery.articles.assign` | Yes | — | Yes | — | — | — |
| `delivery.articles.submit` | Yes | — | Yes | Yes | Yes | — |
| `delivery.articles.approve` | Yes | — | Yes | — | — | — |
| `delivery.articles.publish` | Yes | — | Yes | — | — | — |
| `delivery.articles.review` | Yes | — | Yes | — | — | — |
| `delivery.articles.delete` | Yes | — | — | — | — | — |
| `delivery.scores.view` | Yes | — | Yes | Yes | Yes | — |
| `delivery.scores.record` | Yes | — | Yes | — | — | — |
