# Prototype gap report

Date: 27 December 2026. Audit only: nothing in the portal was fixed or built.

| Item | Value |
|---|---|
| Branch | `feature/portal-2027` |
| Commit | `82649dc` |
| Not committed | 239 changed and 371 new entries. This report describes the working folder, not the commit. |
| Prototype read | `docs/Bough Portal prototype.html` (755 lines). `docs/audit/Bough_Portal_prototype.html` does not exist. |
| Developer brief | Read |
| Not found | `docs/audit/portal-audit-prompt.md` and `docs/audit/2027-feature-status.md` |

**How to read the status**

- **IMPLEMENTED**: works from screen to database with server-side permission, proven by a passing test.
- **BUILT, NOT PROVEN**: all code is connected, but a required part needs an outside service that has never run live here. Tests with a stand-in do not count as proof of the live service.
- **IN PROGRESS**: a part of the prototype screen is missing or cannot be used yet.
- **NOT STARTED**: no meaningful code. No whole screen has this status.
- Flags: **WAITING** (key, verification or decision), **DIFFERS** (built differently on purpose), **SIMULATED** (dry run or sample data).

## 1. Summary

| Screen | Status | What works | What is missing | Flags |
|---|---|---|---|---|
| P1 Overview | IMPLEMENTED | Output, sales, income and costs, writer table, comparison of two writers | Nothing | |
| P2 Lead database | BUILT, NOT PROVEN | Table, board, filters, lead panel, proposal page, conversion | Live Semrush figures, AI drafts and sending | WAITING, SIMULATED, DIFFERS |
| P3 Proposal queue | BUILT, NOT PROVEN | Stages, progress, schedule, limit, weekends, random gaps | Live sending | WAITING, SIMULATED, DIFFERS |
| P4 Find new leads | IN PROGRESS | List upload with column matching and duplicates; dry run of the finder | Real search, live steps on screen, `.xls` files | WAITING, SIMULATED |
| P5 Inbox and outbox | BUILT, NOT PROVEN | Triage, reassigning, replies, files, approval, hold | Live Gmail and WhatsApp | WAITING, SIMULATED, DIFFERS |
| P6 Action plans | IN PROGRESS | Periods with counts, words, assign, plan content, client version | "Add task" on this page; assigning a task here | |
| P7 Clients and record | BUILT, NOT PROVEN | List, figures, terms, writer offer, follow-up | Live figures for the proposal to a former client | WAITING, DIFFERS |
| P8 Editorial calendar | BUILT, NOT PROVEN | Planning, type tabs, writer ranking, client approval | Live brief and draft by AI, Google Docs | WAITING |
| P9 Article editor | BUILT, NOT PROVEN | Shared editing, brief, comments, keywords, stages, scoring by hand | Live AI score, live Google delivery | WAITING, DIFFERS |
| P10 Documents and access | BUILT, NOT PROVEN | Checklist, own prompts, encrypted logins, reminder | Live AI documents | WAITING, DIFFERS |
| P11 Content types | IN PROGRESS | Types, brief, steps and delivery are edited without code | The review points of five types | WAITING |
| P12 Dashboards | IN PROGRESS | All nine tabs, import, gap to calendar, return on content | Conversion path, rising or flat topics, NPS by quarter, review totals | WAITING, DIFFERS |
| P13 Accounting | BUILT, NOT PROVEN | Invoices, weekly rate, checks, reminders, writer pay, revenue | Live Xero; a check mark on the invoice row | WAITING, SIMULATED |
| P14 Reviews and surveys | BUILT, NOT PROVEN | Surveys, ranking, history, satisfaction | Google review link, live email | WAITING, SIMULATED |
| P15 Writers and finder | IMPLEMENTED | Finder, profiles, scores, suggested training | Nothing | |
| P16 Training and policies | BUILT, NOT PROVEN | Modules, quiz, progress, policies, read counts | Live AI drafts | WAITING, DIFFERS |
| P17 Updates and sources | BUILT, NOT PROVEN | Sources, filters, daily reading, client items by access | Live AI summaries | WAITING, DIFFERS |
| P18 Settings | IMPLEMENTED | Services with their real state, roles, defaults | Nothing | DIFFERS |
| P19 Sales overview | IMPLEMENTED | Figures, funnel, waiting list | Nothing | |
| P20 My team | IMPLEMENTED | Pieces to check, emails, clients, writers | Nothing | DIFFERS |
| P21 Upload queue | IMPLEMENTED | Approved pieces, live address, other tasks | Nothing | |
| P22 My work | IN PROGRESS | Pipeline, score, on time, notifications | Hours a week, pieces this month | |
| P23 My feedback | IN PROGRESS | Scores, differences, months, results, timeline | The profile card | |
| P24 Onboarding | IN PROGRESS | Seven steps, all preference questions, drink | Progress bar and count | DIFFERS |
| P25 My pay | IMPLEMENTED | Capped words, amounts, upload, comparison | Nothing | |
| P26 Requests | IMPLEMENTED | Send, earlier requests, answers | Nothing | |
| P27 Ask Bough | BUILT, NOT PROVEN | Questions from own records, plain answer without AI | Live AI answers | WAITING |
| P28 Survey | IMPLEMENTED | 0 to 10, four ratings, comment | Nothing | |

**Totals:** 9 IMPLEMENTED, 12 BUILT, NOT PROVEN, 7 IN PROGRESS, 0 NOT STARTED.

Two data leaks were confirmed. They are in section 4 and are not hidden in these totals.

## 2. Detail per screen

### P1 Overview (Admin)

Path: [AgencyPerformance.jsx:62](../../resources/js/pages/dashboard/AgencyPerformance.jsx#L62) > [AgencyDashboardService.php:29](../../app/Services/Reporting/AgencyDashboardService.php#L29) > permission [Portal2027Grants.php:64](../../app/Services/Authorization/Portal2027Grants.php#L64).

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Pieces today, 7 days, month, new sales, each compared | IMPLEMENTED | `ReportingTest::the_agency_dashboard_compares_like_with_like` | |
| Income, costs and margin | IMPLEMENTED | `RecordsAndCostsTest::costs_count_in_the_overview_and_only_the_right_people_change_them` | The margin stays empty until every cost is known |
| Writer output table | IMPLEMENTED | [WriterService.php:177](../../app/Services/People/WriterService.php#L177) | |
| Compare two writers | IMPLEMENTED | [AgencyPerformance.jsx:38](../../resources/js/pages/dashboard/AgencyPerformance.jsx#L38) | |

The headline figures of the prototype sit lower on our page, below open tasks and pieces to check.

### P2 Lead database (Admin, Sales)

Path: [LeadManager.jsx:30](../../resources/js/pages/sales/components/LeadManager.jsx#L30) > [LeadService.php:46](../../app/Services/Sales/LeadService.php#L46).

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Table and board, search, country and status | IMPLEMENTED | `SalesCompletionTest::the_table_and_the_board_show_what_the_sales_team_needs` | |
| Type tabs with counts | IN PROGRESS | [LeadManager.jsx:56](../../resources/js/pages/sales/components/LeadManager.jsx#L56) | Ours is a list without counts |
| Sales types panel | IMPLEMENTED | [SalesTypes.jsx:11](../../resources/js/pages/sales/components/SalesTypes.jsx#L11) | |
| Messages, send, "sent elsewhere" | BUILT, NOT PROVEN | [LeadService.php:207](../../app/Services/Sales/LeadService.php#L207) | SIMULATED: no real email leaves |
| AI draft of an answer | BUILT, NOT PROVEN | `SalesCompletionTest::claude_drafts_the_answer_and_the_template_helps_without_claude` | WAITING: Claude key |
| Status and convert | IMPLEMENTED | [LeadService.php:259](../../app/Services/Sales/LeadService.php#L259), `SalesTest::leads_are_created_once_and_converted_once_without_commercial_terms` | Only a won lead can be converted |
| Proposal page: private link, views, not indexed, book a call | IMPLEMENTED | `SalesTest::proposal_pages_are_private_until_shared_and_show_plain_text` | |
| Semrush figures, findings and 90-day plan | BUILT, NOT PROVEN | [ProposalService.php:62](../../app/Services/Sales/ProposalService.php#L62) | WAITING: Semrush and Claude |

Sales sees the same screen without the Sales types tab. A Team Leader has no access unless a Super Admin switches it on.

### P3 Proposal queue (Admin, Sales)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Queue with source, stage and progress | IMPLEMENTED | [ProposalService.php:277](../../app/Services/Sales/ProposalService.php#L277), `SalesCompletionTest::the_queue_lists_every_waiting_lead_with_its_step` | |
| Limit, weekends, 3 to 30 minute gaps, 7:30 to 21:00 | IMPLEMENTED | [portal.php:82](../../config/portal.php#L82), `SalesTest::the_schedule_respects_limit_hours_gaps_weekends_and_never_repeats` | DIFFERS: a number from 0 to 200 instead of a 40 to 50 slider |
| Today's sending times | IMPLEMENTED | [OutreachService.php:387](../../app/Services/Sales/OutreachService.php#L387) | On its own Schedule tab |
| Sending | BUILT, NOT PROVEN | [OutreachService.php:334](../../app/Services/Sales/OutreachService.php#L334) | SIMULATED. WAITING: the postal address of the sender and a mail account |

### P4 Find new leads (Admin, Sales)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Niche and area, number, type, find and queue | IN PROGRESS | [LeadFinderService.php:22](../../app/Services/Sales/LeadFinderService.php#L22) | WAITING: Google Places. Without it a dry run shows invented businesses and saves nothing |
| Live steps during a real search | NOT STARTED | [LeadFinder.jsx:14](../../resources/js/pages/sales/components/LeadFinder.jsx#L14) | A real search only ends with a notification |
| Upload CSV or XLSX, column matching, duplicates | IMPLEMENTED | `SalesTest::an_import_is_previewed_then_skips_duplicates_and_bad_rows` | The button is under Lead database, not on this page |
| Upload XLS | NOT STARTED | [SalesController.php:95](../../app/Http/Controllers/Api/Features/SalesController.php#L95) | Refused with an instruction to save it as `.xlsx` |

### P5 Inbox and outbox (Admin, Sales, Team Leader)

Path: [Index.jsx:12](../../resources/js/pages/inbox/Index.jsx#L12) > [InboxService.php:165](../../app/Services/Messaging/InboxService.php#L165) and [OutboxService.php:74](../../app/Services/Messaging/OutboxService.php#L74).

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Person filter with counts | IMPLEMENTED | `InboxCompletionTest::only_those_who_see_everything_filter_by_person` | A list, not tabs |
| Category, person, reason, waiting time, reassign | IMPLEMENTED | [InboxService.php:215](../../app/Services/Messaging/InboxService.php#L215) | |
| Suggested action | IMPLEMENTED | `MessageDecisionTest::confirming_moves_the_piece_and_records_everything` | DIFFERS: a person always confirms |
| AI label and draft | BUILT, NOT PROVEN | `AiAndRecordsTest::triage_labels_a_message_and_only_drafts_a_reply` | WAITING: Claude key |
| Edit, add file, approve and send, hold | IMPLEMENTED | `InboxCompletionTest::approve_and_send_is_one_step_for_the_exact_text_and_the_right_person_only` | DIFFERS: only the client's Team Leader approves, not an Admin |
| Email and WhatsApp in and out | BUILT, NOT PROVEN | [console.php:135](../../routes/console.php#L135) | WAITING and SIMULATED |

- **Admin:** sees all messages, cannot approve.
- **Sales:** sees only their own lead messages and no outbox.
- **Team Leader:** sees the messages and outbox of their clients. This includes invoice reminders with the amount: see leak 2.

### P6 Action plans (Admin, Team Leader, Client)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Client choice, seven periods with counts | IMPLEMENTED | [ActionPlanService.php:38](../../app/Services/Delivery/ActionPlanService.php#L38), `DeliveryWorkflowTest::the_action_plan_counts_dates_and_reminds_about_empty_months` | |
| Words and satisfaction of one client | IMPLEMENTED | [ActionPlanService.php:86](../../app/Services/Delivery/ActionPlanService.php#L86) | |
| Open, plan content, "needs content" | IMPLEMENTED | [ActionPlans.jsx:103](../../resources/js/pages/delivery/ActionPlans.jsx#L103) | |
| Assign | IN PROGRESS | same | Works for pieces, not for tasks |
| Add task | NOT STARTED here | [TaskFormModal.jsx:17](../../resources/js/pages/tasks/components/TaskFormModal.jsx#L17) | The form exists on the Tasks page only |
| Client: words, coming up, three months | IMPLEMENTED | [ActionPlanService.php:60](../../app/Services/Delivery/ActionPlanService.php#L60) | Writer names hidden unless switched on |

### P7 Clients and client record (Admin, Team Leader)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Add client, figures, table | IMPLEMENTED | [ClientFiguresService.php:25](../../app/Services/Clients/ClientFiguresService.php#L25), `ClientManagementTest::admin_can_create_search_filter_update_and_archive_clients` | |
| Status and billing filters | IMPLEMENTED | `ClientBookTest::the_list_filters_new_clients_and_billing` | DIFFERS: lists instead of tabs |
| Manage sources | IMPLEMENTED | [Index.jsx:59](../../resources/js/pages/sales/Index.jsx#L59) | DIFFERS: under Sales types |
| Terms, only for Admins | IMPLEMENTED | [ClientProfileService.php:116](../../app/Services/Clients/ClientProfileService.php#L116) | |
| Writer offer for the Team Leader | IMPLEMENTED | `RoleAccessTest::prices_and_margin_stay_with_admins_while_team_leaders_see_the_offer` | |
| Follow up a former client | IMPLEMENTED | `ClientBookTest::an_archived_client_is_followed_up_only_through_the_outbox` | |
| New proposal for a former client | BUILT, NOT PROVEN | [Index.jsx:14](../../resources/js/pages/clients/Index.jsx#L14) | WAITING: Semrush and Claude |

**Team Leader:** sees only granted clients and no price, retainer or billed total. Confirmed again today by a request check.

### P8 Editorial calendar (Admin, Team Leader, Client)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Research line, gap analysis, rebuild | IMPLEMENTED | [CalendarPlanner.php:48](../../app/Services/Content/CalendarPlanner.php#L48), `KeywordPlanningTest::the_calendar_is_planned_from_keywords_and_sized_to_the_words_a_month` | |
| Type tabs with counts | IMPLEMENTED | [CalendarManager.jsx:117](../../resources/js/pages/clients/components/content/calendar/CalendarManager.jsx#L117) | Shown when there is more than one type |
| Assign with ranking | IMPLEMENTED | [WriterService.php:133](../../app/Services/People/WriterService.php#L133) | An entry without a piece uses a plain list |
| Generate brief and draft | BUILT, NOT PROVEN | [ContentGenerator.php:37](../../app/Services/Delivery/ContentGenerator.php#L37) | WAITING: Claude key |
| Google Doc links | BUILT, NOT PROVEN | [api.php:211](../../routes/api.php#L211) | WAITING: Google |
| Performance of a live piece | BUILT, NOT PROVEN | [PiecePerformance.php:16](../../app/Services/Delivery/PiecePerformance.php#L16) | WAITING: Google and Semrush |
| Client: approve or request changes | IMPLEMENTED | `DeliveryWorkflowTest::the_client_can_ask_for_changes_and_the_ai_check_cannot_block_or_repeat` | |

The calendar page is closed to writers, but its data is not: see leak 1.

### P9 Article editor (Admin, Team Leader, Writer)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| List with search, up next, finished | IMPLEMENTED | [EditorService.php:135](../../app/Services/Delivery/EditorService.php#L135) | A separate page instead of a side list |
| Live document that saves by itself | IMPLEMENTED | `CollaborationTest::the_shared_text_is_saved_with_its_history` | |
| Status | IMPLEMENTED | [DeliveryWorkflowService.php:69](../../app/Services/Delivery/DeliveryWorkflowService.php#L69) | DIFFERS: fixed steps instead of a free choice |
| Brief, outline, prompts, comments | IMPLEMENTED | [EditorWorkspace.jsx:39](../../resources/js/pages/delivery/editor/EditorWorkspace.jsx#L39) | |
| Word range, pay cap, keywords | IMPLEMENTED | [EditorWorkspace.jsx:39](../../resources/js/pages/delivery/editor/EditorWorkspace.jsx#L39) | |
| Submit | IMPLEMENTED | `DeliveryWorkflowTest::a_piece_goes_from_the_calendar_to_published` | |
| AI score | BUILT, NOT PROVEN | `AiAndRecordsTest::the_ai_score_is_limited_recorded_and_costed` | WAITING: Claude key |
| Deliver to Google, Word, email, WordPress | BUILT, NOT PROVEN | [PieceDelivery.php:25](../../app/Services/Delivery/PieceDelivery.php#L25) | Word works. Google and WordPress WAITING |
| Deliver as Upwork message | IN PROGRESS | [PieceDelivery.php:38](../../app/Services/Delivery/PieceDelivery.php#L38) | Recorded only; a person copies the text |

**Writer:** the list and the editor hold only their own pieces (`DeliveryWorkflowTest::writers_reach_only_their_own_delivery_work`).

### P10 Documents and access (Admin, Team Leader)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Types needed, verified or not | IMPLEMENTED | [DocumentChecklist.jsx:18](../../resources/js/pages/clients/components/profile/DocumentChecklist.jsx#L18), `ClientBookTest::new_document_types_wait_for_an_admin` | Appears after choosing a client |
| Open, generate with AI | BUILT, NOT PROVEN | [DocumentDraftService.php:63](../../app/Services/Clients/DocumentDraftService.php#L63) | WAITING: Claude key |
| New type with name and prompt | IMPLEMENTED | [DocumentDraftService.php:52](../../app/Services/Clients/DocumentDraftService.php#L52) | DIFFERS: an Admin adds the prompt in a second step |
| Access details | IMPLEMENTED | [ClientProfileService.php:176](../../app/Services/Clients/ClientProfileService.php#L176), `RoleAccessTest::client_logins_are_encrypted_and_revealing_one_is_logged` | DIFFERS: in the client record, not on the Documents page |
| Chase | IMPLEMENTED | `ClientBookTest::requested_access_is_chased_through_the_outbox` | The email itself is SIMULATED |

### P11 Content types (Admin, Team Leader)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Brief, steps, delivery and quality check per type | IMPLEMENTED | [ContentTypeService.php:83](../../app/Services/Content/ContentTypeService.php#L83) | The details are in a dialog, not in the table |
| Admins add types without code | IMPLEMENTED | `ContentTypesAndOverviewsTest::an_admin_renames_and_adds_types_and_pieces_follow` | |
| Three-point check | IN PROGRESS | [ContentTypeService.php:111](../../app/Services/Content/ContentTypeService.php#L111) | WAITING: the points for Video, Social, Podcast, Webcast and Email were never written down |

**Team Leader:** can read the page, not change it.

### P12 Dashboards (Admin, Team Leader, Client)

Path: [PerformanceDashboard.jsx:26](../../resources/js/pages/reporting/PerformanceDashboard.jsx#L26) > [PerformanceService.php:49](../../app/Services/Reporting/PerformanceService.php#L49).

| Tab | Status | Evidence | Missing |
|---|---|---|---|
| Overview | IN PROGRESS | `ReportingTest::imported_positions_drive_the_dashboard_and_missing_ones_are_not_zero` | The conversion path is NOT STARTED. Estimated traffic is a chart, not a figure at the top |
| Return on content | IMPLEMENTED | [ContentReturnService.php:38](../../app/Services/Reporting/ContentReturnService.php#L38) | DIFFERS: only for staff who may see prices |
| Content performance | BUILT, NOT PROVEN | [PerformanceDashboard.jsx:113](../../resources/js/pages/reporting/PerformanceDashboard.jsx#L113) | WAITING: Google |
| Intent and brand | IN PROGRESS | [PerformanceDashboard.jsx:126](../../resources/js/pages/reporting/PerformanceDashboard.jsx#L126) | Whether a topic is rising or flat |
| Positions | IMPLEMENTED | [PerformanceDashboard.jsx:133](../../resources/js/pages/reporting/PerformanceDashboard.jsx#L133) | |
| URL leaderboard | IMPLEMENTED | [PerformanceDashboard.jsx:145](../../resources/js/pages/reporting/PerformanceDashboard.jsx#L145) | Named "Pages" |
| Gap analysis, add to calendar | IMPLEMENTED | `KeywordPlanningTest::chosen_gap_keywords_join_the_calendar_once` | Clients cannot add, as in the prototype |
| Quick wins | IMPLEMENTED | [PerformanceDashboard.jsx:146](../../resources/js/pages/reporting/PerformanceDashboard.jsx#L146) | |
| Keyword tracker with chart | IMPLEMENTED | [PerformanceDashboard.jsx:173](../../resources/js/pages/reporting/PerformanceDashboard.jsx#L173) | One keyword at a time, the last 60 measurements |
| Client reviews | IN PROGRESS | [PerformanceDashboard.jsx:169](../../resources/js/pages/reporting/PerformanceDashboard.jsx#L169) | A list only: no NPS by quarter and no totals |

- **Team Leader:** granted clients only, no return on content.
- **Client:** eight tabs without costs, return, competitors or reviews. See the question in section 5.
- Figures enter by file today. Semrush and Google are not connected.

### P13 Accounting (Admin)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Paid, outstanding, overdue, drafts | IMPLEMENTED | [InvoiceService.php:56](../../app/Services/Money/InvoiceService.php#L56) | |
| View, PDF, Word | IMPLEMENTED | `MoneyCompletionTest::an_invoice_is_a_real_pdf_with_the_details_it_was_issued_with` | WAITING: address and bank details |
| Mark paid, follow up | IMPLEMENTED | [InvoiceService.php:216](../../app/Services/Money/InvoiceService.php#L216) | |
| Drafts for next month | IMPLEMENTED | `ClientBookTest::next_month_drafts_are_created_once_and_can_be_printed` | |
| Exchange rates | IMPLEMENTED | [FxService.php:29](../../app/Services/Money/FxService.php#L29), `MoneyTest::the_exchange_rate_of_the_issue_week_is_fixed_on_the_invoice` | WAITING: choose the source, or enter the rate each week |
| Checks | IMPLEMENTED | `MoneyCompletionTest::checks_name_double_numbers_double_retainers_and_missing_details` | In a dialog; the invoice row has no mark |
| Reminders after 7, 14 and 21 days | BUILT, NOT PROVEN | [InvoiceService.php:246](../../app/Services/Money/InvoiceService.php#L246) | SIMULATED. See leak 2 |
| Xero | BUILT, NOT PROVEN | [XeroLedger.php:21](../../app/Services/Money/XeroLedger.php#L21) | WAITING: connection |
| Writer invoices: breakdown, mismatch, approve matched | IMPLEMENTED | `MoneyCompletionTest::matching_writer_invoices_are_approved_together_and_others_wait` | WAITING: the day of the pay run |
| Revenue | IMPLEMENTED | `MoneyTest::revenue_groups_issued_invoices_by_month_and_client` | |

An Admin cannot issue or void an invoice or approve writer pay unless a Super Admin grants it: [InvoiceService.php:201](../../app/Services/Money/InvoiceService.php#L201).

### P14 Reviews and surveys (Admin, Team Leader)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Four figures | IMPLEMENTED | [Reviews.jsx:31](../../resources/js/pages/reporting/Reviews.jsx#L31) | No growth in this quarter |
| Rank by answer, stars or satisfaction | IMPLEMENTED | [Reviews.jsx:26](../../resources/js/pages/reporting/Reviews.jsx#L26) | |
| Previous scores, comments, history, satisfaction | IMPLEMENTED | [SatisfactionService.php:23](../../app/Services/Reporting/SatisfactionService.php#L23) | |
| Survey every six months | IMPLEMENTED | `ClientPortalTest::a_survey_is_sent_at_most_every_six_months_and_answered_once` | Opens after the Team Leader releases it |
| Send review ask | BUILT, NOT PROVEN | [SurveyService.php:112](../../app/Services/Reporting/SurveyService.php#L112) | WAITING: Google review link. SIMULATED |
| Google reviews | IMPLEMENTED | [SurveyService.php:127](../../app/Services/Reporting/SurveyService.php#L127) | DIFFERS: a person records each review |

**Team Leader:** sees granted clients only.

### P15 Writers and writer finder (Admin, Team Leader)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Best writer by topic and type | IMPLEMENTED | `ContentTypesAndOverviewsTest::the_best_writer_is_found_by_topic_and_type` | |
| Table and profile | IMPLEMENTED | [WriterService.php:67](../../app/Services/People/WriterService.php#L67) | |
| Scores, areas to improve, training | IMPLEMENTED | `PeopleCompletionTest::the_writer_profile_shows_scores_reasons_and_suggested_training` | |

**Team Leader:** sees writers of their clients or team ([WriterService.php:47](../../app/Services/People/WriterService.php#L47)). They do not see pay rates.

### P16 Training and policies (Admin, Team Leader, VA, Writer)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Modules with progress, verified or draft | IMPLEMENTED | `PeopleCompletionTest::training_is_checked_before_it_is_published_and_progress_counts_the_slides` | |
| Create with topic and format | BUILT, NOT PROVEN | [LearningService.php:95](../../app/Services/People/LearningService.php#L95) | WAITING: Claude key |
| Slides, video with voice, quiz | IMPLEMENTED | [Slides.jsx:11](../../resources/js/pages/people/training/Slides.jsx#L11) | DIFFERS: the browser reads the text aloud |
| Edit in the article editor | IMPLEMENTED | [ModuleEditor.jsx:18](../../resources/js/pages/people/training/ModuleEditor.jsx#L18) | DIFFERS: its own editor |
| Policies: version, audience, read count, upload | IMPLEMENTED | `PeopleCompletionTest::a_policy_of_an_admin_waits_for_a_super_admin` | |
| Mark as read | IMPLEMENTED | `RoleAccessTest::quiz_answers_stay_on_the_server_and_policies_need_a_new_confirmation_per_version` | |

- **Writer and VA:** see published items for their role only.
- **Team Leader:** manages training only when a Super Admin switches it on. The prototype shows "Create a module" to Team Leaders.

### P17 Updates and sources (Admin, Sales, Team Leader, VA, Writer)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Topic and source filters | IMPLEMENTED | [LearningService.php:325](../../app/Services/People/LearningService.php#L325) | |
| Sources: add and remove | IMPLEMENTED | `PeopleCompletionTest::a_source_can_go_while_its_updates_stay_and_an_update_does_not_come_back` | |
| Daily reading of websites | IMPLEMENTED | [UpdatePuller.php:30](../../app/Services/People/UpdatePuller.php#L30) | Proven with stand-in feeds |
| LinkedIn | IMPLEMENTED | `PeopleCompletionTest::a_linkedin_post_is_pasted_and_topics_can_be_chosen` | DIFFERS: posts are pasted by hand, LinkedIn has no feed |
| AI summary | BUILT, NOT PROVEN | [UpdatePuller.php:81](../../app/Services/People/UpdatePuller.php#L81) | WAITING: Claude key |

Every role sees client items only for clients they may open: [LearningService.php:336](../../app/Services/People/LearningService.php#L336).

### P18 Settings (Admin)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Integrations | IMPLEMENTED | [PlatformInfo.jsx:18](../../resources/js/pages/settings/PlatformInfo.jsx#L18) | Shows the real state, never sample text |
| Roles | IMPLEMENTED | [PlatformInfo.jsx:44](../../resources/js/pages/settings/PlatformInfo.jsx#L44) | Names of people are on the Team page |
| Defaults | IMPLEMENTED | `ContentTypesAndOverviewsTest::defaults_are_for_super_admins_and_are_used` | DIFFERS: only a Super Admin changes them |

### P19 Sales overview (Sales)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Sent and limit, replies, meetings, queue | IMPLEMENTED | [TeamOverviewService.php:77](../../app/Services/Workspaces/TeamOverviewService.php#L77) | |
| Funnel | IMPLEMENTED | `ContentTypesAndOverviewsTest::the_sales_overview_counts_each_step` | |
| Waiting on you | IMPLEMENTED | `SalesCompletionTest::the_overview_names_who_waits_and_compares_with_last_week` | |

### P20 My team (Team Leader)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Sent to you, last 24 hours, AI score | IMPLEMENTED | [TeamOverview.jsx:33](../../resources/js/pages/dashboard/TeamOverview.jsx#L33) | One list, combined with "Needs your approval" |
| Client emails waiting | IMPLEMENTED | [WaitingEmails.jsx:18](../../resources/js/pages/inbox/components/WaitingEmails.jsx#L18) | |
| Clients this month, writers this week | IMPLEMENTED | `ContentTypesAndOverviewsTest::a_team_leader_sees_only_the_own_team` | |
| Notifications | IMPLEMENTED | [api.php:96](../../routes/api.php#L96) | DIFFERS: under the bell |

### P21 Upload queue (VA)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Approved pieces with document and site | IMPLEMENTED | `DeliveryWorkflowTest::the_upload_queue_lists_approved_work_and_lets_an_assistant_record_it` | |
| Live address, mark live | IMPLEMENTED | [DeliveryWorkflowService.php:647](../../app/Services/Delivery/DeliveryWorkflowService.php#L647) | Team Leader and client are notified |
| Other tasks | IMPLEMENTED | [Uploads.jsx:52](../../resources/js/pages/delivery/Uploads.jsx#L52) | |

### P22 My work (Writer)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Score and on time | IMPLEMENTED | [WriterSummary.jsx:13](../../resources/js/pages/people/writers/WriterSummary.jsx#L13) | |
| Pieces this month, hours a week | IN PROGRESS | same | Ours shows pieces in progress and words in 90 days instead |
| Pipeline | IMPLEMENTED | [EditorService.php:173](../../app/Services/Delivery/EditorService.php#L173) | |
| Notifications | IMPLEMENTED | [WriterSummary.jsx:29](../../resources/js/pages/people/writers/WriterSummary.jsx#L29) | |

### P23 My feedback (Writer)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Profile card | IN PROGRESS | [WriterFeedback.jsx:18](../../resources/js/pages/people/writers/WriterFeedback.jsx#L18) | Team Leader, best topics and types and drink are not on this page |
| Score by area, improve, training | IMPLEMENTED | `PeopleCompletionTest::the_writer_profile_shows_scores_reasons_and_suggested_training` | |
| AI and Team Leader score with difference | IMPLEMENTED | [WriterService.php:75](../../app/Services/People/WriterService.php#L75) | |
| Month by month, results, timeline | IMPLEMENTED | [WriterService.php:244](../../app/Services/People/WriterService.php#L244) | Results need Google and Semrush |

### P24 Onboarding and preferences (Writer)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Seven steps | IMPLEMENTED | [WriterService.php:31](../../app/Services/People/WriterService.php#L31) | |
| Progress | IN PROGRESS | [MyWork.jsx:62](../../resources/js/pages/delivery/MyWork.jsx#L62) | No "6 of 7" and no bar |
| Ratings for 28 sectors, 11 types, length, tone, audience, goals | IMPLEMENTED | [WriterService.php:85](../../app/Services/People/WriterService.php#L85) | Proven by an earlier browser run on the test database; no automated test |
| Favourite drink | IMPLEMENTED | same | |

DIFFERS: steps and preferences are two tabs.

### P25 My pay (Writer)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| Amount per piece with the cap | IMPLEMENTED | `MoneyTest::writer_pay_is_capped_and_a_difference_is_never_approved_silently` | |
| Upload and comparison | IMPLEMENTED | [WriterPayService.php:63](../../app/Services/Money/WriterPayService.php#L63) | A difference up to $1 counts as a match |

### P26 Requests, P27 Ask Bough, P28 Survey (Client)

| Element or action | Status | Evidence | Missing |
|---|---|---|---|
| P26 Send a request | IMPLEMENTED | `ClientPortalTest::a_request_reaches_the_team_leader` | |
| P26 Earlier requests with answers | IMPLEMENTED | `ClientNotificationsFinalTest::a_client_hears_that_a_request_was_answered_only_when_the_answer_was_sent` | |
| P27 Suggested questions, chat | BUILT, NOT PROVEN | [ClientPortalService.php:172](../../app/Services/Portal/ClientPortalService.php#L172), `ClientPortalTest::ask_bough_sends_only_the_clients_own_records` | WAITING: Claude key. Without it a plain summary appears |
| P28 Score, four ratings, comment, send | IMPLEMENTED | [SurveyService.php:134](../../app/Services/Reporting/SurveyService.php#L134) | |

## 3. Workflows

"Works" means a test passes on the test database. No workflow has run with a live outside service.

| Workflow | Result | Exact step where it stops |
|---|---|---|
| W1 Lead > proposal > send > reply > won > client | IN PROGRESS | **Step 1:** without Google Places the finder saves nothing. With an uploaded list it continues to **the scheduled send**, which is only simulated. Email replies are not read until Gmail is connected; a person can enter them. Won and conversion work. |
| W2 Brief > draft > submit > AI score > Team Leader > client > live > dashboard | BUILT, NOT PROVEN | It does not break. The **AI score** is skipped without a Claude key and the piece still reaches the Team Leader. The last step, **figures on the dashboard**, stays empty until Google and Semrush are connected or a file is imported. |
| W3 Changes > revise > resubmit | IMPLEMENTED | No stop. The note becomes a comment for the writer: [DeliveryWorkflowService.php:379](../../app/Services/Delivery/DeliveryWorkflowService.php#L379). |
| W4 Message > triage > reply > approval > sent | BUILT, NOT PROVEN | **Sent:** the last step is simulated. Messages from the portal arrive; email and WhatsApp wait for their connection. |
| W5 Approved work > pay > upload > mismatch > approval | IMPLEMENTED | No stop. A Super Admin approves, or an Admin who was granted it. Paying the writer happens outside the portal. |
| W6 Invoice > AUD > reminder > paid | BUILT, NOT PROVEN | **Issuing in another currency** stops until the rate of that week exists, and no automatic source is chosen. **Sending the reminder** is simulated. Marking as paid works by hand. |
| W7 Policy > notified > read | IMPLEMENTED | No stop. A policy by an Admin first waits for a Super Admin. |

Tests: W2 `DeliveryWorkflowTest::a_piece_goes_from_the_calendar_to_published`; W3 `DeliveryWorkflowTest::the_client_can_ask_for_changes_and_the_ai_check_cannot_block_or_repeat`; W4 `OutboxApprovalTest::an_email_leaves_only_after_the_responsible_team_leader_approves_it`; W5 `MoneyTest::writer_pay_is_capped_and_a_difference_is_never_approved_silently`; W6 `MoneyTest::reminders_are_drafted_once_per_step_and_never_sent`; W7 `PeopleCompletionTest::a_policy_of_an_admin_waits_for_a_super_admin`.

## 4. Permission and data-leak problems

Both leaks were reproduced on `boughdigital_testing` with invented records, with row-level security on and off.

**Leak 1. Writers can read the plan of other writers.** Repeats prototype problem 3.

- A writer opens a client they work for, then Content > Calendar. They see every planned piece with the writer's name, title, stage and internal notes. The export holds the same list.
- Cause: the rule for the calendar checks the client, not the writer: [ContentCalendarEntryPolicy.php:14](../../app/Policies/ContentCalendarEntryPolicy.php#L14) and [ContentCalendarService.php:84](../../app/Services/Content/ContentCalendarService.php#L84).
- With row-level security off, the links to the other writer's draft are included too. With it on, they are not.
- Older articles that never entered the workflow are also visible to every writer of the client, text included: [ArticleService.php:60](../../app/Services/Content/ArticleService.php#L60) and [ArticlePolicy.php:34](../../app/Policies/ArticlePolicy.php#L34).
- The MCP tool `list_calendar` uses the same rule: [ListCalendar.php:32](../../app/Mcp/Tools/Content/ListCalendar.php#L32). This was read in the code, not tried.
- The brief says writers do not see other writers.

**Leak 2. A Team Leader sees invoice amounts.** Related to prototype problem 1.

- Invoice reminders wait in the outbox for the client's Team Leader. The text names the invoice total: [InvoiceService.php:270](../../app/Services/Money/InvoiceService.php#L270).
- The Accounting pages are correctly closed to them (refused with 403).
- Two rules collide: only the Team Leader approves client email, and Team Leaders do not see client prices. This needs a decision, see section 5.

**Point to know, not a leak.** The writer offer is the client price less the margin. A Team Leader who knows the standard margin can work out the price. The brief asks for this offer.

**The five prototype problems**

| Problem | In our portal |
|---|---|
| 1. Billing and retainer totals shown to Team Leaders | Not repeated on Clients. The invoice reminder does show a total (leak 2) |
| 2. Writer names shown to clients | Not repeated. Names appear only when switched on for that client: [ClientPortalService.php:80](../../app/Services/Portal/ClientPortalService.php#L80) |
| 3. A writer sees another writer's pieces | Not repeated in the editor. **Repeated in the client's calendar** (leak 1) |
| 4. Invoices converted at the latest rate | Not repeated. The rate of the issue week is fixed on the invoice |
| 5. Robert shown as Admin | Not repeated. Super Admin and Admin are separate, and an Admin cannot approve payments unless granted: [Portal2027Grants.php:29](../../app/Services/Authorization/Portal2027Grants.php#L29) |

## 5. Conflicts and decisions for Robert

1. **Should clients see "Content cost" and ROI on their dashboard?** The prototype shows both. The brief hides costs from clients, so ours are hidden.
2. **Who approves invoice reminders?** The brief says Robert is told and the reminder is drafted for approval. AGENTS.md says only the Team Leader approves client email. Options: a Super Admin approves invoice email, or the reminder leaves out the amount.
3. **May a VA see the whole calendar and writer names of their clients?** Today they do. The brief lists only the upload queue, tasks, training and updates.
4. **May Team Leaders create training?** The prototype shows it. Ours needs a switch.
5. **Is a daily limit up to 200 acceptable?** The brief and the prototype say 40 to 50.
6. **Which source gives the weekly exchange rate?** Xero, the European Central Bank, or by hand.
7. **What are the review points** for Video, Social, Podcast, Webcast and Email?
8. **Business details:** postal address of the sender, invoice and bank details, Google review link, day of the pay run.

Deliberate differences, not counted as missing:

| Prototype | Ours | Reason |
|---|---|---|
| An Admin approves client email | Only the client's Team Leader | AGENTS.md |
| A message or status choice moves a piece | A person confirms, in fixed steps | AGENTS.md |
| Integrations say "Connected" | Only after the service answered | AGENTS.md |
| LinkedIn is read daily | Posts are pasted | LinkedIn has no feed |
| A row of buttons | Three-dot menu | AGENTS.md |

## 6. Built in our portal but not in the prototype

- Several workspaces, a platform area and editable role permissions
- Upwork: job search, scoring, proposals and Connects (Super Admin only)
- MCP access for Claude with personal tokens
- Two-factor sign-in, Google sign-in and one-time sign-in links for clients
- Row-level security, an activity log and MCP call logs
- Sales: warm-up, follow-ups, texts, blocked addresses, results, clients to name
- Client reports, competitors and link prospects
- Crawl of the client's site, AI settings per client, client questionnaire
- Writer ranking, writer of the month and a quality process
- AI costs, other costs, prices per content type
- Versions of pieces and prompts, live updates between users

## 7. Next 10 tasks

| # | Task | Screen | Reason | Depends on | Done when |
|---|---|---|---|---|---|
| 1 | Limit the calendar and older articles to a writer's own work, in page, API, export and MCP | P8, P9 | Confirmed leak | Nothing | A test shows that a writer cannot read a colleague's entry or article in any of the four ways, in both database modes |
| 2 | Keep invoice amounts away from Team Leaders | P5, P13 | Confirmed leak | Decision 2 | A Team Leader can no longer read an invoice total, and reminders can still be approved |
| 3 | Connect Claude and check each AI step once | P5, P8, P9, P10, P16, P17, P27 | The largest group of unproven parts | API key and budget | Label, brief, draft, score, document, module, summary and answer each succeed once on staging with invented data |
| 4 | Connect a mailbox and prove one approved send to our own address | P2, P3, P5, P14 | W1, W4 and W6 end in a simulation | Google verification, postal address | One email leaves after approval, its reply arrives in the inbox, and no client is contacted |
| 5 | Connect Google Places, and show the steps of a real search | P4 | W1 stops at its first step | Google Places key | A real search shows its steps and adds leads without duplicates |
| 6 | Connect Semrush, Search Console and Analytics | P2, P8, P12, P23 | Dashboards depend on imported files | Accounts, and Semrush consent for AI use | One client's figures match the source and arrive daily |
| 7 | Connect Xero, choose the rate source and enter invoice details | P13 | Live accounting is unproven | Decisions 6 and 8 | A draft invoice appears in Xero, and a foreign invoice uses the rate of its week |
| 8 | Add "Add task" and task assignment to Action plans | P6 | Missing button | Nothing | A task made there appears in the right period, with the same permission as on the Tasks page |
| 9 | Complete the dashboards: conversion path, rising or flat topics, NPS by quarter, review totals | P12 | Missing parts | Task 6 for real figures; decision 1 | Each part shows recorded figures, or says that there are none |
| 10 | Close the small gaps: review points, writer figures, profile card, onboarding progress, type counts, mark on the invoice row, `.xls` | P2, P4, P11, P13, P22, P23, P24 | Needed for IMPLEMENTED | Decision 7 for P11 | Each element is on its screen and has a test |

## 8. Checks run

| Check | Result |
|---|---|
| Test database confirmed as `boughdigital_testing` | PASS |
| Whole automated suite, row-level security off | PASS, 1030 of 1030 |
| Whole automated suite, row-level security on | PASS, 1030 of 1030 |
| Can a writer read a colleague's work? | **FAIL**: leak 1 |
| Can a Team Leader read an invoice total? | **FAIL**: leak 2 |
| Prices hidden from Team Leaders on Clients, client record and Accounting | PASS |
| Writer names and costs absent from the client portal answers | PASS |
| Visual check at 1440 and 390 pixels, viewing only | PASS: 55 combinations of role and screen opened with test accounts, no sideways scrolling, no unexpected browser errors |
| Visual check of your own signed-in session | NOT RUN |
| Live outside services | NOT RUN, on purpose |
| Forms on development data, migrations, seeders, commit, push | NOT RUN, on purpose |
| Pint and build | NOT RUN: no code changed |

- The visual check compared the first view of each screen. Dialogs, panels and further tabs were compared in the code.
- The visual check used the testing database. It added and removed its own invented records there.
- The suite does not contain tests for the two leaks, which is why it passes.
- Every IMPLEMENTED and NOT STARTED result was checked again against the code before this report was finished.
