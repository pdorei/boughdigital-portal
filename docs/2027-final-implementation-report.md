# Portal 2027: final report

> **Older report.** The current state is in the [completion tracker](2027-completion-tracker.md) and the [gap analysis](implementation-gap-analysis.md). Counts below were made before the stricter audit.

26 December 2026. Nothing was committed, pushed or deployed.

**The portal runs sales, delivery, client approval, billing and reporting in one place.** 133 of 188 requirements are built and verified, and 37 are built and wait for one test with a real account. The rest needs an account, a server or a decision. **It is ready for staging, not for production.** See [production-readiness.md](production-readiness.md).

| Read this | For |
|---|---|
| [Progress and remaining work](2027-implementation-progress.md) | What is open, decisions, what changed since the last report |
| [Requirements audit](2027-requirements-audit.md) | All 188 requirements with evidence |
| [Row-level security report](2027-rls-activation-report.md) | Activation in the local database and the data check |
| [Outside services](external-credentials-checklist.md) | How to connect each one |
| [Browser report](2027-browser-test-report.md), [load test](2027-load-test-report.md), [security review](2027-security-review.md) | Test results |
| [Hosting](hosting-requirements.md), [releases](deployment-strategy.md), [backup and recovery](backup-and-recovery.md) | Going live |

## Added on 26 December, after the first report

- **Planning:** gap analysis, planning next month from keywords with a preview, an Editorial calendar page, results and documents in the calendar.
- **Files** on messages and leads, and policies as files.
- **Money:** other costs by month, exchange rates in Accounting, invoice drafts for clients who pay per piece, return on content.
- **Claude:** website review for proposals, client documents, news summaries, report wording, tone of messages, prompts and outline in the editor.
- **Connections:** Semrush, Slack and email copies, news from websites. Tested with invented answers only.
- **Second round:** decisions on client messages, connections to Google, Xero, WhatsApp, WordPress and Places, keyword gaps, a safe staging mode, faster lists. Listed in [progress](2027-implementation-progress.md).
- **Database:** three more migrations, `2026_12_26_001000` to `001200`, and row-level security in the local database.

## Modules

| Module | Before | New or changed | Tables | Permissions |
|---|---|---|---|---|
| Sign-in | Password | Two-factor, required for Admins; client email links, Google sign-in | `magic_links`; columns on `users` | None |
| Roles | Seven roles, no Sales features, Client directory only | Sales pages, client portal, 74 permissions | `role_permissions` (132 rows added) | See the [matrix](2027-role-permission-matrix.md) |
| Sales | None | Leads, import, board, proposal pages, schedule, finder dry run | `leads`, `lead_messages`, `lead_proposals`, `outreach_sends`, `sales_types`, `email_suppressions` | `sales.*` |
| Inbox | None | Messages, labels, client email with approval, notifications | `inbox_messages`, `outbox_messages`, `outbox_approvals`, `user_notifications` | `inbox.*` |
| Delivery | Articles with a simple status | Stages, editor, versions, comments, scoring, upload queue, action plans | `article_transitions`, `article_versions`, `article_comments`; columns on `articles`, `article_scores` and `tasks` | `delivery.workflow`, `.comments`, `.uploads`, `.action_plans` |
| Clients | Records, tasks, documents | Commercial terms, contacts, logins, checklist, figures, follow-ups | `client_commercials`, `client_access_details`, `document_types`; columns on `clients` and `documents` | `commercial.*` |
| Client portal | Name and website list | Dashboard, content approval, action plan, requests, Ask Bough, survey, reports | `ask_messages` | `portal.*` |
| People | Team list | Writer profiles, matching, onboarding, training, policies, updates | `writer_profiles`, `training_modules`, `training_results`, `policies`, `policy_versions`, `policy_reads`, `update_sources`, `news_items` | `people.*` |
| Money | None | Client invoices, exchange rates, writer pay, revenue | `invoices`, `invoice_lines`, `fx_rates`, `writer_invoices`, `writer_invoice_events` | `money.*` |
| Reporting | Counts on the dashboard | Agency comparison, keyword positions, satisfaction, surveys, reviews | `client_metrics`, `tracked_keywords`, `keyword_positions`, `surveys`, `client_reviews` | `reporting.*` |
| AI | Claude for Upwork | Versioned prompts, cost log, nine uses | `prompts`, `prompt_versions`, `ai_runs` | Super Admin; `reporting.ai_costs` |
| Upwork | Super Admin only | One count query changed | None | None |

## Architecture

- Every change goes through a service. Pages and APIs share the same services. No second permission system or status system was added.
- One class moves pieces through delivery, one approves and sends client email, and one hands mail to the mail server.
- Laravel, React and PostgreSQL were kept instead of Next.js and Supabase, as your instructions require.

## Database

Nine migrations, `2026_12_26_000100` to `000900`, add 41 tables. They were run on the development database after backups. In existing tables only `migrations` and `role_permissions` changed; the 117 earlier grants are unchanged. The migrations cannot be rolled back, by design.

## Tests

| Check | Result |
|---|---|
| Automated tests | PASS: 720 tests, 7,288 assertions, 0 failed |
| The same tests with row-level security | PASS: 720 tests, 7,288 assertions, 0 failed |
| Browser workflow checks | PASS: 298 of 298 |
| Browser page checks, 8 widths | PASS: 92 page and role combinations |
| Other browsers, test builds and imitated phones | PASS: 258 of 258 |
| Every page for every account, on a copy of the data | PASS: 3,159 requests, 0 server errors |
| Load, 5 to 50 people, on this computer | PASS: 0 errors |
| Outside services with invented answers | PASS |
| Real Safari, real phones, staging, independent security test | NOT RUN |
| Live outside services | NOT RUN |
| Production build | PASS |
| Pint | PASS |
| Production deployment | NOT RUN |

Automated tests used `boughdigital_testing`. Details are in the [browser report](2027-browser-test-report.md).

## Outside blockers

See [outside services](external-credentials-checklist.md).

## Known limitations

- Reminder days for invoices are in `config/portal.php`, not on a settings page.
- A real S3 bucket was not tested.
- The remaining gaps are listed one by one in [progress and remaining work](2027-implementation-progress.md).

## Before going live

1. Back up the production database, then upload the code and built files and run the migrations from **Admin → Database**. Work through the [release checklist](deployment-checklist.md).
2. Set a Team Leader on each client and check the grants under **Admin → Roles & Permissions**.
3. Leave `PORTAL_OUTBOUND_MAIL` at `dry_run` until one real email to your own address has worked.

## Files

The list below is from the first report and does not include the files added afterwards. `git status` shows everything.

### Permissions and roles

Created (5):

- `app/Services/Authorization/Portal2027Grants.php`
- `app/Support/Routing/IntendedPath.php`
- `app/Support/Routing/WorkspaceFeatures.php`
- `database/migrations/2026_12_26_000100_add_portal_2027_permissions.php`
- `tests/Feature/Portal2027/RoleAccessTest.php`

Modified (10):

- `app/Enums/UserRole.php`
- `app/Http/Middleware/EnsureWorkspaceAccess.php`
- `app/Services/Authorization/PermissionRegistry.php`
- `app/Services/Authorization/RolePermissionService.php`
- `app/Services/Authorization/WorkspacePermissions.php`
- `app/Support/Routing/ReservedWorkspaceSlugs.php`
- `resources/js/context/AuthContext.jsx`
- `tests/Feature/Security/DynamicPermissionsTest.php`
- `tests/Feature/Users/WorkspaceRoleTest.php`
- `tests/Feature/Users/WorkspaceSelectionTest.php`

### Sign-in

Created (19):

- `app/Console/Commands/ResetTwoFactorCommand.php`
- `app/Http/Controllers/Auth/GoogleSignInController.php`
- `app/Http/Controllers/Auth/MagicLinkController.php`
- `app/Http/Controllers/Auth/TwoFactorController.php`
- `app/Http/Middleware/RequireTwoFactorSetup.php`
- `app/Models/MagicLink.php`
- `app/Services/Auth/GoogleSignInService.php`
- `app/Services/Auth/MagicLinkService.php`
- `app/Services/Auth/SignInService.php`
- `app/Services/Auth/TwoFactorService.php`
- `resources/js/components/layout/TwoFactorReminder.jsx`
- `resources/js/pages/admin/users/components/ResetTwoFactor.jsx`
- `resources/js/pages/auth/MagicLink.jsx`
- `resources/js/pages/auth/MagicLinkConfirm.jsx`
- `resources/js/pages/auth/TwoFactorChallenge.jsx`
- `resources/js/pages/auth/TwoFactorSettings.jsx`
- `resources/js/pages/auth/components/QrCode.jsx`
- `tests/Feature/Portal2027/SignInTest.php`
- `tests/Feature/Security/TwoFactorTest.php`

Modified (2):

- `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
- `resources/js/pages/auth/Login.jsx`

### Upwork (count query only)

Created (0):

- None

Modified (10):

- `app/Http/Requests/Upwork/UpworkSampleRequest.php`
- `app/Jobs/Upwork/DiscoverUpworkJobs.php`
- `app/Jobs/Upwork/ExpireUpworkItems.php`
- `app/Jobs/Upwork/GenerateUpworkProposal.php`
- `app/Jobs/Upwork/ScoreUpworkJob.php`
- `app/Services/Upwork/UpworkOverviewService.php`
- `tests/Feature/Upwork/UpworkManualCheckTest.php`
- `tests/Feature/Upwork/UpworkProfileTest.php`
- `tests/Feature/Upwork/UpworkSafeguardsTest.php`
- `tests/Feature/Upwork/UpworkSecurityTest.php`

### AI and prompts

Created (10):

- `app/Http/Controllers/Admin/Api/OperationsController.php`
- `app/Models/AiRun.php`
- `app/Models/Prompt.php`
- `app/Models/PromptVersion.php`
- `app/Services/Ai/AiContext.php`
- `app/Services/Ai/AiService.php`
- `app/Services/Ai/DefaultPrompts.php`
- `resources/js/api/operations.js`
- `resources/js/pages/admin/operations/Index.jsx`
- `tests/Feature/Portal2027/AiAndRecordsTest.php`

Modified (1):

- `app/Services/Anthropic/ClaudeClient.php`

### Sales

Created (37):

- `app/Enums/LeadStatus.php`
- `app/Enums/ProposalStage.php`
- `app/Http/Controllers/Api/Features/SalesController.php`
- `app/Http/Controllers/Public/ProposalPageController.php`
- `app/Jobs/Sales/BuildProposal.php`
- `app/Jobs/Sales/SendDueOutreach.php`
- `app/Models/EmailSuppression.php`
- `app/Models/Lead.php`
- `app/Models/LeadMessage.php`
- `app/Models/LeadProposal.php`
- `app/Models/OutreachSend.php`
- `app/Models/SalesType.php`
- `app/Services/Clients/ClientOutreachService.php`
- `app/Services/Clients/TeamLeaderService.php`
- `app/Services/Sales/LeadFinderService.php`
- `app/Services/Sales/LeadImportService.php`
- `app/Services/Sales/LeadService.php`
- `app/Services/Sales/OutreachService.php`
- `app/Services/Sales/ProposalService.php`
- `app/Services/Sales/SpreadsheetReader.php`
- `database/migrations/2026_12_26_000300_create_portal_2027_sales_and_inbox.php`
- `resources/js/api/sales.js`
- `resources/js/pages/sales/Index.jsx`
- `resources/js/pages/sales/components/LeadDrawer.jsx`
- `resources/js/pages/sales/components/LeadFinder.jsx`
- `resources/js/pages/sales/components/LeadImportModal.jsx`
- `resources/js/pages/sales/components/LeadManager.jsx`
- `resources/js/pages/sales/components/LeadProposal.jsx`
- `resources/js/pages/sales/components/ProposalQueue.jsx`
- `resources/js/pages/sales/components/SalesOverview.jsx`
- `resources/js/pages/sales/components/SalesTypes.jsx`
- `resources/js/pages/sales/components/SendSchedule.jsx`
- `resources/js/pages/sales/components/leadFields.js`
- `resources/views/public/proposal.blade.php`
- `resources/views/public/unsubscribe.blade.php`
- `tests/Feature/Portal2027/SalesTest.php`
- `tests/Feature/Portal2027/TeamLeaderTest.php`

Modified (1):

- `resources/js/pages/admin/upwork/Proposals.jsx`

### Inbox and client email

Created (19):

- `app/Enums/InboxCategory.php`
- `app/Enums/MessageChannel.php`
- `app/Enums/OutboxStatus.php`
- `app/Http/Controllers/Api/Features/InboxController.php`
- `app/Jobs/Messaging/TriageMessage.php`
- `app/Models/InboxMessage.php`
- `app/Models/OutboxApproval.php`
- `app/Models/OutboxMessage.php`
- `app/Services/Messaging/InboxService.php`
- `app/Services/Messaging/OutboundMail.php`
- `app/Services/Messaging/OutboxService.php`
- `app/Services/Messaging/TriageRules.php`
- `resources/js/api/inbox.js`
- `resources/js/pages/inbox/Index.jsx`
- `resources/js/pages/inbox/components/MessageDrawer.jsx`
- `resources/js/pages/inbox/components/MessageList.jsx`
- `resources/js/pages/inbox/components/Outbox.jsx`
- `resources/views/public/layout.blade.php`
- `tests/Feature/Portal2027/OutboxApprovalTest.php`

Modified (0):

- None

### Clients

Created (15):

- `app/Enums/AccessStatus.php`
- `app/Enums/BillingModel.php`
- `app/Http/Controllers/Api/Features/ClientProfileController.php`
- `app/Models/ClientAccessDetail.php`
- `app/Models/ClientCommercial.php`
- `app/Models/ClientContact.php`
- `app/Models/DocumentType.php`
- `app/Services/Clients/ClientFiguresService.php`
- `app/Services/Clients/ClientProfileService.php`
- `resources/js/api/clientProfile.js`
- `resources/js/hooks/useClientChoices.js`
- `resources/js/pages/clients/components/profile/ClientProfile.jsx`
- `resources/js/pages/clients/components/profile/DocumentChecklist.jsx`
- `resources/js/pages/documents/components/DocumentSharingModal.jsx`
- `tests/Feature/Portal2027/ClientBookTest.php`

Modified (20):

- `app/Http/Controllers/Api/ClientController.php`
- `app/Http/Requests/Clients/ClientRequest.php`
- `app/Http/Requests/Documents/StoreDocumentRequest.php`
- `app/Http/Resources/ClientDocumentResource.php`
- `app/Http/Resources/ClientResource.php`
- `app/Models/Client.php`
- `app/Models/ClientDocument.php`
- `app/Services/Clients/ClientService.php`
- `resources/js/api/clients.js`
- `resources/js/pages/clients/Index.jsx`
- `resources/js/pages/clients/components/ClientForm.jsx`
- `resources/js/pages/clients/components/ClientOverview.jsx`
- `resources/js/pages/clients/components/ClientTable.jsx`
- `resources/js/pages/clients/components/ClientTabs.jsx`
- `resources/js/pages/clients/components/content/articles/ArticleTable.jsx`
- `resources/js/pages/clients/components/content/calendar/CalendarFormModal.jsx`
- `resources/js/pages/clients/components/content/calendar/CalendarManager.jsx`
- `resources/js/pages/clients/components/content/calendar/CalendarTable.jsx`
- `resources/js/pages/documents/components/DocumentManager.jsx`
- `resources/js/pages/documents/components/DocumentTable.jsx`

### Client portal

Created (14):

- `app/Http/Controllers/Api/Features/PortalController.php`
- `app/Models/AskMessage.php`
- `app/Services/Portal/ClientPortalService.php`
- `resources/js/api/clientPortal.js`
- `resources/js/hooks/usePortalClient.js`
- `resources/js/layouts/PortalLayout.jsx`
- `resources/js/pages/portal/ActionPlan.jsx`
- `resources/js/pages/portal/Ask.jsx`
- `resources/js/pages/portal/ContentPlan.jsx`
- `resources/js/pages/portal/Home.jsx`
- `resources/js/pages/portal/Reports.jsx`
- `resources/js/pages/portal/Requests.jsx`
- `resources/js/pages/portal/Survey.jsx`
- `tests/Feature/Portal2027/ClientPortalTest.php`

Modified (0):

- None

### Money

Created (26):

- `app/Enums/Currency.php`
- `app/Enums/InvoiceStatus.php`
- `app/Enums/WriterInvoiceStatus.php`
- `app/Http/Controllers/Api/Features/MoneyController.php`
- `app/Jobs/Money/DraftInvoiceReminders.php`
- `app/Models/FxRate.php`
- `app/Models/Invoice.php`
- `app/Models/InvoiceLine.php`
- `app/Models/WriterInvoice.php`
- `app/Models/WriterInvoiceEvent.php`
- `app/Services/Money/FxService.php`
- `app/Services/Money/InvoiceService.php`
- `app/Services/Money/WriterPayService.php`
- `database/migrations/2026_12_26_000500_create_portal_2027_money_and_reporting.php`
- `resources/js/api/money.js`
- `resources/js/pages/accounting/Index.jsx`
- `resources/js/pages/accounting/components/AiCosts.jsx`
- `resources/js/pages/accounting/components/InvoiceForm.jsx`
- `resources/js/pages/accounting/components/Invoices.jsx`
- `resources/js/pages/accounting/components/PayLines.jsx`
- `resources/js/pages/accounting/components/Revenue.jsx`
- `resources/js/pages/accounting/components/WriterInvoices.jsx`
- `resources/js/pages/people/MyPay.jsx`
- `resources/js/utils/money.js`
- `resources/views/public/invoice.blade.php`
- `tests/Feature/Portal2027/MoneyTest.php`

Modified (0):

- None

### People and training

Created (23):

- `app/Http/Controllers/Api/Features/PeopleController.php`
- `app/Models/NewsItem.php`
- `app/Models/Policy.php`
- `app/Models/PolicyRead.php`
- `app/Models/PolicyVersion.php`
- `app/Models/TrainingModule.php`
- `app/Models/TrainingResult.php`
- `app/Models/UpdateSource.php`
- `app/Models/WriterProfile.php`
- `app/Services/People/LearningService.php`
- `app/Services/People/WriterService.php`
- `config/writer_preferences.php`
- `database/migrations/2026_12_26_000400_create_portal_2027_delivery_and_people.php`
- `resources/js/api/people.js`
- `resources/js/pages/people/Updates.jsx`
- `resources/js/pages/people/training/Index.jsx`
- `resources/js/pages/people/training/ModuleEditor.jsx`
- `resources/js/pages/people/training/ModuleViewer.jsx`
- `resources/js/pages/people/training/Modules.jsx`
- `resources/js/pages/people/training/Policies.jsx`
- `resources/js/pages/people/writers/Index.jsx`
- `resources/js/pages/people/writers/WriterFeedback.jsx`
- `resources/js/pages/people/writers/WriterPreferences.jsx`

Modified (1):

- `app/Policies/ArticlePolicy.php`

### Reporting

Created (22):

- `app/Http/Controllers/Api/Features/ReportingController.php`
- `app/Jobs/Reporting/DraftKeywordReports.php`
- `app/Models/ClientMetric.php`
- `app/Models/ClientReview.php`
- `app/Models/KeywordPosition.php`
- `app/Models/Survey.php`
- `app/Models/TrackedKeyword.php`
- `app/Services/Reporting/AgencyDashboardService.php`
- `app/Services/Reporting/KeywordReportService.php`
- `app/Services/Reporting/PerformanceService.php`
- `app/Services/Reporting/SatisfactionService.php`
- `app/Services/Reporting/SurveyService.php`
- `resources/js/api/reporting.js`
- `resources/js/components/charts/BarList.jsx`
- `resources/js/components/charts/ColumnChart.jsx`
- `resources/js/pages/dashboard/AgencyPerformance.jsx`
- `resources/js/pages/delivery/editor/KeywordPanel.jsx`
- `resources/js/pages/reporting/Performance.jsx`
- `resources/js/pages/reporting/PerformanceDashboard.jsx`
- `resources/js/pages/reporting/Reviews.jsx`
- `resources/js/utils/keywords.js`
- `tests/Feature/Portal2027/ReportingTest.php`

Modified (1):

- `resources/js/pages/admin/upwork/Review.jsx`

### Delivery

Created (33):

- `app/Enums/ArticleStage.php`
- `app/Enums/DeliveryScoreCategory.php`
- `app/Http/Controllers/Api/Features/DeliveryController.php`
- `app/Jobs/Delivery/ScoreArticle.php`
- `app/Models/ArticleCollaboration.php`
- `app/Models/ArticleComment.php`
- `app/Models/ArticleTransition.php`
- `app/Models/ArticleVersion.php`
- `app/Models/WorkspaceContentType.php`
- `app/Services/Content/ContentTypeService.php`
- `app/Services/Delivery/ActionPlanService.php`
- `app/Services/Delivery/CollaborationService.php`
- `app/Services/Delivery/DeliveryWorkflowService.php`
- `app/Services/Delivery/EditorService.php`
- `app/Support/Content/AsContentType.php`
- `app/Support/Content/ContentTypeValue.php`
- `resources/js/api/delivery.js`
- `resources/js/hooks/useDraft.js`
- `resources/js/pages/delivery/ActionPlans.jsx`
- `resources/js/pages/delivery/MyWork.jsx`
- `resources/js/pages/delivery/Pieces.jsx`
- `resources/js/pages/delivery/Uploads.jsx`
- `resources/js/pages/delivery/editor/BriefPanel.jsx`
- `resources/js/pages/delivery/editor/CommentsPanel.jsx`
- `resources/js/pages/delivery/editor/EditorWorkspace.jsx`
- `resources/js/pages/delivery/editor/HistoryPanel.jsx`
- `resources/js/pages/delivery/editor/Index.jsx`
- `resources/js/pages/delivery/editor/ScorePanel.jsx`
- `resources/js/pages/delivery/editor/StageBar.jsx`
- `resources/js/pages/delivery/editor/TextEditor.jsx`
- `resources/js/pages/settings/ContentTypes.jsx`
- `tests/Feature/Portal2027/ContentTypesAndOverviewsTest.php`
- `tests/Feature/Portal2027/DeliveryWorkflowTest.php`

Modified (19):

- `app/Enums/ContentType.php`
- `app/Http/Requests/Content/CalendarEntryRequest.php`
- `app/Http/Requests/Tasks/TaskRequest.php`
- `app/Http/Resources/ArticleResource.php`
- `app/Http/Resources/TaskResource.php`
- `app/Models/Article.php`
- `app/Models/ArticleScore.php`
- `app/Models/ContentCalendarEntry.php`
- `app/Models/Task.php`
- `app/Services/Content/ArticleService.php`
- `app/Services/Content/ArticleWorkflow.php`
- `app/Services/Tasks/TaskService.php`
- `resources/js/pages/content/articles/Show.jsx`
- `resources/js/pages/tasks/components/TaskFormModal.jsx`
- `resources/js/pages/tasks/components/TaskManager.jsx`
- `tests/Feature/Core/ArticleTest.php`
- `tests/Feature/Core/ContentCalendarTest.php`
- `tests/Feature/Core/ContentPillarTest.php`
- `tests/Feature/Core/TaskManagementTest.php`

### Shared

Created (58):

- `app/Console/Commands/RowSecurityCommand.php`
- `app/Contracts/RunsInWorkspace.php`
- `app/Contracts/RunsOnPlatform.php`
- `app/Database/ContextualPostgresConnection.php`
- `app/Events/PortalChanged.php`
- `app/Http/Controllers/Admin/Api/PortalDefaultsController.php`
- `app/Http/Controllers/Admin/Api/QueueController.php`
- `app/Http/Controllers/Api/DashboardController.php`
- `app/Http/Controllers/Api/Features/FeatureController.php`
- `app/Http/Controllers/Api/Features/NotificationController.php`
- `app/Http/Controllers/CollaborationController.php`
- `app/Jobs/WorkspaceStep.php`
- `app/Models/Concerns/BelongsToWorkspace.php`
- `app/Models/UserNotification.php`
- `app/Services/Integrations/IntegrationStatusService.php`
- `app/Services/Notifications/PortalNotifier.php`
- `app/Services/Platform/PortalDefaults.php`
- `app/Services/Queue/QueueHealth.php`
- `app/Services/Realtime/RealtimeSignals.php`
- `app/Services/Security/RowLevelSecurity.php`
- `app/Services/Workspaces/TeamOverviewService.php`
- `app/Services/Workspaces/WaitingWorkService.php`
- `app/Support/Tenancy/DatabaseContext.php`
- `app/Support/WordDocument.php`
- `collaboration/server.mjs`
- `config/broadcasting.php`
- `config/portal.php`
- `config/reverb.php`
- `database/migrations/2026_12_26_000200_create_portal_2027_foundations.php`
- `database/migrations/2026_12_26_000600_add_two_factor_grace_to_users.php`
- `database/migrations/2026_12_26_000700_require_an_active_team_leader_for_client_email.php`
- `database/migrations/2026_12_26_000800_create_article_collaborations.php`
- `database/migrations/2026_12_26_000900_create_content_types.php`
- `resources/js/api/portalDefaults.js`
- `resources/js/api/queue.js`
- `resources/js/components/forms/FormModal.jsx`
- `resources/js/components/layout/NotificationBell.jsx`
- `resources/js/components/ui/Resource.jsx`
- `resources/js/components/ui/RichText.jsx`
- `resources/js/editor/format.js`
- `resources/js/editor/schema.js`
- `resources/js/hooks/useAction.js`
- `resources/js/hooks/useCollaboration.js`
- `resources/js/hooks/useLive.js`
- `resources/js/hooks/useResource.js`
- `resources/js/hooks/useUrlTab.js`
- `resources/js/pages/admin/settings/Defaults.jsx`
- `resources/js/pages/admin/system/QueuePanel.jsx`
- `resources/js/pages/dashboard/TeamOverview.jsx`
- `resources/js/realtime/connection.js`
- `routes/channels.php`
- `routes/collaboration.php`
- `tests/Concerns/CreatesPortalFixtures.php`
- `tests/Feature/Core/PrivateStorageTest.php`
- `tests/Feature/Portal2027/CollaborationTest.php`
- `tests/Feature/Runtime/QueueTest.php`
- `tests/Feature/Runtime/RealtimeTest.php`
- `tests/Feature/Security/RowLevelSecurityTest.php`

Modified (60):

- `.env.example`
- `AGENTS.md`
- `app/Console/Commands/MigrateWorkspaceStorage.php`
- `app/Enums/ActivityEvent.php`
- `app/Http/Controllers/Admin/Api/UserController.php`
- `app/Http/Controllers/Pages/WorkspacePageController.php`
- `app/Http/Resources/UserResource.php`
- `app/Models/User.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/Audit/ActivityLogger.php`
- `app/Services/Database/DatabaseMaintenanceService.php`
- `app/Services/Storage/StorageSettingsService.php`
- `app/Services/Users/UserService.php`
- `app/Services/Workspaces/WorkspaceDeletionService.php`
- `app/Services/Workspaces/WorkspaceStorageService.php`
- `app/View/Composers/PortalComposer.php`
- `bootstrap/app.php`
- `composer.json`
- `composer.lock`
- `config/database.php`
- `config/filesystems.php`
- `config/horizon.php`
- `config/queue.php`
- `package-lock.json`
- `package.json`
- `phpunit.xml`
- `resources/css/app.css`
- `resources/js/api/client.js`
- `resources/js/api/users.js`
- `resources/js/api/workspaces.js`
- `resources/js/components/layout/Sidebar.jsx`
- `resources/js/components/layout/Topbar.jsx`
- `resources/js/components/layout/UserMenu.jsx`
- `resources/js/constants/routes.js`
- `resources/js/layouts/AppLayout.jsx`
- `resources/js/pages/admin/System.jsx`
- `resources/js/pages/admin/settings/Index.jsx`
- `resources/js/pages/admin/upwork/Jobs.jsx`
- `resources/js/pages/admin/upwork/Overview.jsx`
- `resources/js/pages/admin/users/Show.jsx`
- `resources/js/pages/dashboard/Dashboard.jsx`
- `resources/js/pages/settings/Index.jsx`
- `resources/js/router/index.jsx`
- `resources/js/utils/status.js`
- `routes/ai.php`
- `routes/api.php`
- `routes/console.php`
- `routes/web.php`
- `tests/Feature/Admin/DatabaseMaintenanceTest.php`
- `tests/Feature/Admin/DatabaseMigrationsTest.php`
- `tests/Feature/Admin/DatabaseRollbackSafetyTest.php`
- `tests/Feature/Admin/PendingMigrationsTest.php`
- `tests/Feature/Core/ClientAiConfigTest.php`
- `tests/Feature/Core/ClientCompetitorTest.php`
- `tests/Feature/Core/ClientIntegrationTest.php`
- `tests/Feature/Core/ClientManagementTest.php`
- `tests/Feature/Core/DocumentLibraryTest.php`
- `tests/Feature/Users/MultiWorkspaceTest.php`
- `tests/Feature/Users/WorkspaceAdminAccessTest.php`
- `tests/TestCase.php`
