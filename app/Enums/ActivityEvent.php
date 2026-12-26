<?php

namespace App\Enums;

use Illuminate\Support\Str;

enum ActivityEvent: string
{
    case PermissionsChanged = 'role.permissions_changed';
    case PermissionsReset = 'role.permissions_reset';
    case GrantsChanged = 'workspace.client_grants_changed';
    case UserLogin = 'user.login';
    case UserProfileUpdated = 'user.profile_updated';
    case UserPasswordChanged = 'user.password_changed';
    case UserCreated = 'user.created';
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

    case TaskCreated = 'task.created';
    case TaskUpdated = 'task.updated';
    case TaskAssigned = 'task.assigned';
    case TaskStatusChanged = 'task.status_changed';
    case TaskDeleted = 'task.deleted';

    case IntegrationConnected = 'integration.connected';
    case IntegrationUpdated = 'integration.updated';
    case IntegrationDisconnected = 'integration.disconnected';
    case IntegrationDeleted = 'integration.deleted';

    case ContentPillarCreated = 'content_pillar.created';
    case ContentPillarUpdated = 'content_pillar.updated';
    case ContentPillarDeleted = 'content_pillar.deleted';
    case CalendarEntryCreated = 'content_calendar.created';
    case CalendarEntryUpdated = 'content_calendar.updated';
    case CalendarEntryDeleted = 'content_calendar.deleted';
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
            self::ArticleScored => 'Scored an article',
            self::ClientAiConfigUpdated => 'Updated AI configuration',
            self::ClientAiConfigReset => 'Reset AI configuration',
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
