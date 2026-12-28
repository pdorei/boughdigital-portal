<?php

namespace App\Enums;

use Illuminate\Support\Str;

enum ActivityEvent: string
{
    case PermissionsChanged = 'role.permissions_changed';
    case PermissionsReset = 'role.permissions_reset';
    case GrantsChanged = 'workspace.client_grants_changed';
    case PromptUpdated = 'prompt.updated';
    case PromptVerified = 'prompt.verified';
    case ClientCommercialsUpdated = 'client.commercials_updated';
    case ClientAccessUpdated = 'client.access_updated';
    case ClientAccessRevealed = 'client.access_revealed';
    case ArticleStageChanged = 'article.stage_changed';
    case OutboxDrafted = 'outbox.drafted';
    case OutboxEdited = 'outbox.edited';
    case OutboxApproved = 'outbox.approved';
    case OutboxOwnerApproved = 'outbox.owner_approved';
    case OutboxCancelled = 'outbox.cancelled';
    case OutboxHeld = 'outbox.held';
    case ClientReleaseRequested = 'client.release_requested';
    case ClientReleaseApproved = 'client.release_approved';
    case ClientReleaseDeclined = 'client.release_declined';
    case McpTokenIssued = 'mcp_token.issued';
    case McpTokenRevoked = 'mcp_token.revoked';
    case OutboxSent = 'outbox.sent';
    case OutboxSimulated = 'outbox.simulated';
    case OutboxAnswered = 'outbox.answered_in_portal';
    case InboxReceived = 'inbox.received';
    case InboxReassigned = 'inbox.reassigned';
    case InboxReplied = 'inbox.replied';
    case InboxReplyDrafted = 'inbox.reply_drafted';
    case InboxDecided = 'inbox.decided';
    case LeadCreated = 'lead.created';
    case LeadUpdated = 'lead.updated';
    case LeadDeleted = 'lead.deleted';
    case LeadsImported = 'lead.imported';
    case AddressBlocked = 'sales.address_blocked';
    case AddressUnblocked = 'sales.address_unblocked';
    case EmailTemplateSaved = 'sales.template_saved';
    case LeadConverted = 'lead.converted';
    case ProposalPublished = 'proposal.published';
    case ProposalExamplesChanged = 'proposal.examples_changed';
    case ScheduleUpdated = 'sales.schedule_updated';
    case OutreachApproved = 'sales.email_approved';
    case SchedulePaused = 'sales.schedule_paused';
    case ScheduleResumed = 'sales.schedule_resumed';
    case WriterProfileUpdated = 'writer.profile_updated';
    case WriterStepAdded = 'writer.step_added';
    case WriterMessageSent = 'writer.message_sent';
    case WriterAwarded = 'writer.awarded';
    case PolicySubmitted = 'policy.submitted';
    case PolicyPublished = 'policy.published';
    case PolicyDeclined = 'policy.declined';
    case PolicyRead = 'policy.read';
    case TrainingUpdated = 'training.updated';
    case UpdateRemoved = 'update.removed';
    case InvoiceCreated = 'invoice.created';
    case InvoiceIssued = 'invoice.issued';
    case InvoicePaid = 'invoice.paid';
    case XeroDraftCreated = 'invoice.xero_draft_created';
    case WordPressDraftCreated = 'article.wordpress_draft_created';
    case TrackerSynced = 'integration.tracker_synced';
    case InvoiceVoided = 'invoice.voided';
    case CostSaved = 'cost.saved';
    case InvoiceDetailsUpdated = 'invoice.details_updated';
    case CostDeleted = 'cost.deleted';
    case WriterInvoiceUploaded = 'writer_invoice.uploaded';
    case WriterInvoiceReviewed = 'writer_invoice.reviewed';
    case WriterPaymentApproved = 'writer_invoice.payment_approved';
    case FxRateSaved = 'fx_rate.saved';
    case SurveySent = 'survey.sent';
    case SurveyCompleted = 'survey.completed';
    case TwoFactorEnabled = 'user.two_factor_enabled';
    case TwoFactorDisabled = 'user.two_factor_disabled';
    case ClientWithoutLeader = 'client.without_team_leader';
    case ContentTypeSaved = 'workspace.content_type_saved';
    case DefaultsUpdated = 'platform.defaults_updated';
    case RetentionUpdated = 'platform.retention_updated';
    case ProviderDataRemoved = 'platform.provider_data_removed';
    case TwoFactorReset = 'user.two_factor_reset';
    case RecoveryCodesRenewed = 'user.recovery_codes_renewed';
    case RecoveryCodeUsed = 'user.recovery_code_used';
    case MagicLinkUsed = 'user.magic_link_used';

    case UserLogin = 'user.login';
    case UserProfileUpdated = 'user.profile_updated';
    case UserPasswordChanged = 'user.password_changed';
    case UserCreated = 'user.created';
    case UserInvited = 'user.invited';
    case UserUpdated = 'user.updated';
    case UserActivated = 'user.activated';
    case UserDeactivated = 'user.deactivated';
    case UserDeleted = 'user.deleted';

    case WorkspaceCreated = 'workspace.created';
    case WorkspaceUpdated = 'workspace.updated';
    case WorkspaceSlugChanged = 'workspace.slug_changed';
    case WorkspaceSettingsUpdated = 'workspace.settings_updated';
    case WorkspaceActivated = 'workspace.activated';
    case WorkspaceDeactivated = 'workspace.deactivated';
    case WorkspaceDeleted = 'workspace.deleted';
    case WorkspaceLogoUploaded = 'workspace.logo_uploaded';
    case WorkspaceLogoReplaced = 'workspace.logo_replaced';
    case WorkspaceLogoRemoved = 'workspace.logo_removed';
    case WorkspaceMemberActivated = 'workspace.member_activated';
    case WorkspaceMemberDeactivated = 'workspace.member_deactivated';
    case WorkspaceMemberAdded = 'workspace.member_added';
    case WorkspaceMemberRemoved = 'workspace.member_removed';
    case WorkspaceMemberRoleChanged = 'workspace.member_role_changed';

    case ClientCreated = 'client.created';
    case ClientUpdated = 'client.updated';
    case ClientArchived = 'client.archived';
    case ClientRestored = 'client.restored';
    case ClientDeleted = 'client.deleted';
    case ClientAiConfigUpdated = 'client.ai_config_updated';
    case ClientAiConfigReset = 'client.ai_config_reset';

    case CompetitorCreated = 'competitor.created';
    case CompetitorUpdated = 'competitor.updated';
    case CompetitorDeleted = 'competitor.deleted';

    case LinkProspectCreated = 'link_prospect.created';
    case LinkProspectUpdated = 'link_prospect.updated';
    case LinkProspectDeleted = 'link_prospect.deleted';
    case LinkRecorded = 'link.recorded';
    case LinkRemoved = 'link.removed';

    case TaskCreated = 'task.created';
    case TaskUpdated = 'task.updated';
    case TaskAssigned = 'task.assigned';
    case TaskStatusChanged = 'task.status_changed';
    case TaskDeleted = 'task.deleted';
    case TimeLogged = 'time_entry.logged';
    case TimeChanged = 'time_entry.changed';
    case TimeDeleted = 'time_entry.deleted';
    case TaskCategoryChanged = 'task_category.changed';
    case TaskCategoryDeleted = 'task_category.deleted';

    case IntegrationConnected = 'integration.connected';
    case IntegrationUpdated = 'integration.updated';
    case IntegrationDisconnected = 'integration.disconnected';
    case IntegrationDeleted = 'integration.deleted';
    case IntegrationChecked = 'integration.checked';

    case ContentPillarCreated = 'content_pillar.created';
    case ContentPillarUpdated = 'content_pillar.updated';
    case ContentPillarDeleted = 'content_pillar.deleted';
    case CalendarEntryCreated = 'content_calendar.created';
    case CalendarEntryUpdated = 'content_calendar.updated';
    case CalendarEntryDeleted = 'content_calendar.deleted';
    case CalendarExported = 'content_calendar.exported';
    case CrawlUploaded = 'site_crawl.uploaded';
    case CrawlDeleted = 'site_crawl.deleted';
    case DocumentReceived = 'document.received';
    case CalendarPlanned = 'content_calendar.planned';
    case ArticleCreated = 'article.created';
    case ArticleUpdated = 'article.updated';
    case ArticleDeleted = 'article.deleted';
    case ArticleScored = 'article.scored';

    case DocumentUploaded = 'document.uploaded';
    case DocumentLinked = 'document.linked';
    case DocumentUpdated = 'document.updated';
    case DocumentDeleted = 'document.deleted';

    case UpworkConnected = 'upwork.connected';
    case UpworkDisconnected = 'upwork.disconnected';
    case UpworkSettingsUpdated = 'upwork.settings_updated';
    case UpworkJobReviewed = 'upwork.job_reviewed';
    case UpworkProposalApproved = 'upwork.proposal_approved';
    case UpworkProposalEdited = 'upwork.proposal_edited';
    case UpworkProposalRejected = 'upwork.proposal_rejected';
    case UpworkProposalSent = 'upwork.proposal_sent';
    case UpworkProposalSubmitted = 'upwork.proposal_submitted';
    case UpworkProposalSubmitFailed = 'upwork.proposal_submit_failed';
    case UpworkProposalSubmissionUnknown = 'upwork.proposal_submission_unknown';
    case UpworkProposalSubmissionResolved = 'upwork.proposal_submission_resolved';
    case UpworkProfileUpdated = 'upwork.profile_updated';
    case UpworkSampleCreated = 'upwork.sample_created';
    case UpworkSampleUpdated = 'upwork.sample_updated';
    case UpworkSampleDeleted = 'upwork.sample_deleted';
    case UpworkSyncManual = 'upwork.sync_manual';
    case UpworkCategoryCreated = 'upwork.category_created';
    case UpworkCategoryUpdated = 'upwork.category_updated';
    case UpworkCategoryDeleted = 'upwork.category_deleted';
    case PlatformIntegrationUpdated = 'platform_integration.updated';
    case PlatformIntegrationChecked = 'platform_integration.checked';
    case DatabaseMigrated = 'database.migrated';
    case DatabaseMigrationFailed = 'database.migration_failed';
    case DatabaseBatchRolledBack = 'database.batch_rolled_back';
    case DatabaseMigrationRolledBack = 'database.migration_rolled_back';
    case DatabaseRollbackFailed = 'database.rollback_failed';
    case DatabaseSeeded = 'database.seeded';
    case DatabaseSeedFailed = 'database.seed_failed';
    case DatabaseOperationRefused = 'database.operation_refused';

    public function label(): string
    {
        return match ($this) {
            self::UserLogin => 'Signed in',
            self::UserProfileUpdated => 'Updated their profile',
            self::UserPasswordChanged => 'Changed their password',
            self::WorkspaceMemberActivated => 'Activated a team member',
            self::WorkspaceMemberDeactivated => 'Deactivated a team member',
            self::WorkspaceMemberAdded => 'Added a team member',
            self::WorkspaceMemberRemoved => 'Removed a team member',
            self::WorkspaceMemberRoleChanged => 'Changed a team member role',
            self::TaskStatusChanged => 'Changed task status',
            self::CalendarEntryCreated => 'Added a calendar entry',
            self::CalendarEntryUpdated => 'Updated a calendar entry',
            self::CalendarEntryDeleted => 'Deleted a calendar entry',
            self::CalendarExported => 'Exported the content calendar',
            self::CrawlUploaded => 'Uploaded a website crawl',
            self::CrawlDeleted => 'Deleted a website crawl',
            self::DocumentReceived => 'Sent a file from the client portal',
            self::CalendarPlanned => 'Planned calendar entries from keywords',
            self::OutboxOwnerApproved => 'Approved a reminder as Super Admin',
            self::OutboxCancelled => 'Cancelled an email to a client',
            self::ArticleScored => 'Scored an article',
            self::ClientAiConfigUpdated => 'Updated AI configuration',
            self::ClientReleaseRequested => 'Asked to show something to a client',
            self::ClientReleaseApproved => 'Released something to a client',
            self::ClientReleaseDeclined => 'Declined to show something to a client',
            self::McpTokenIssued => 'Made an MCP token',
            self::McpTokenRevoked => 'Revoked an MCP token',
            self::ClientAiConfigReset => 'Reset AI configuration',
            self::RetentionUpdated => 'Changed how long outside data is kept',
            self::ProviderDataRemoved => 'Removed expired outside data',
            self::UpworkConnected => 'Connected Upwork',
            self::UpworkDisconnected => 'Disconnected Upwork',
            self::UpworkSettingsUpdated => 'Updated Upwork settings',
            self::UpworkJobReviewed => 'Reviewed an Upwork job',
            self::UpworkProposalApproved => 'Approved an Upwork proposal',
            self::UpworkProposalEdited => 'Edited an Upwork proposal',
            self::UpworkProposalRejected => 'Rejected an Upwork proposal',
            self::UpworkProposalSent => 'Marked an Upwork proposal as sent',
            self::UpworkProposalSubmitted => 'Sent an Upwork proposal through the API',
            self::UpworkProposalSubmitFailed => 'Tried to send an Upwork proposal through the API',
            self::UpworkProposalSubmissionUnknown => 'Sent an Upwork proposal whose outcome is unknown',
            self::UpworkProposalSubmissionResolved => 'Recorded whether an Upwork proposal was sent',
            self::UpworkProfileUpdated => 'Updated the Upwork profile',
            self::UpworkSampleCreated => 'Added an Upwork work sample',
            self::UpworkSampleUpdated => 'Updated an Upwork work sample',
            self::UpworkSampleDeleted => 'Deleted an Upwork work sample',
            self::UpworkSyncManual => 'Checked Upwork for new jobs',
            self::UpworkCategoryCreated => 'Added an Upwork category',
            self::UpworkCategoryUpdated => 'Updated an Upwork category',
            self::UpworkCategoryDeleted => 'Deleted an Upwork category',
            self::PlatformIntegrationUpdated => 'Updated a platform connection',
            self::PlatformIntegrationChecked => 'Checked a platform connection',
            self::DatabaseMigrated => 'Ran pending migrations',
            self::DatabaseMigrationFailed => 'Running migrations failed',
            self::DatabaseBatchRolledBack => 'Rolled back a migration batch',
            self::DatabaseMigrationRolledBack => 'Rolled back a migration',
            self::DatabaseRollbackFailed => 'Rolling back failed',
            self::DatabaseSeeded => 'Ran a seeder',
            self::DatabaseSeedFailed => 'Running a seeder failed',
            self::DatabaseOperationRefused => 'Database operation refused',
            default => Str::of($this->value)->replace(['.', '_'], ' ')->ucfirst()->toString(),
        };
    }

    /**
     * Rows written before this catalogue existed keep their raw action string.
     */
    public static function labelFor(string $action): string
    {
        return self::tryFrom($action)?->label()
            ?? Str::of($action)->replace(['.', '_'], ' ')->ucfirst()->toString();
    }
}
