<?php

namespace App\Enums;

use App\Models\User;
use App\Models\Workspace;

/** What an MCP token may be used for. It only narrows: every tool still checks the owner's current role and permissions. */
enum McpScope: string
{
    case ClientsRead = 'clients.read';
    case ClientsWrite = 'clients.write';
    case DocumentsRead = 'documents.read';
    case DocumentsLink = 'documents.link';
    case TasksRead = 'tasks.read';
    case ArticlesRead = 'articles.read';
    case CalendarRead = 'calendar.read';
    case InboxRead = 'inbox.read';
    case ReportsRead = 'reports.read';
    case ClientSettingsRead = 'client_settings.read';
    case ClientSettingsWrite = 'client_settings.write';
    case DocumentsCreate = 'documents.create';
    case TasksWrite = 'tasks.write';
    case TimeLog = 'time.log';
    case ArticlesWrite = 'articles.write';
    case CalendarWrite = 'calendar.write';
    case ScoresRead = 'scores.read';
    case WritersRead = 'writers.read';
    case KeywordsRead = 'keywords.read';
    case PromptsRead = 'prompts.read';
    case LinksRead = 'links.read';
    case LinksWrite = 'links.write';

    private const FIRST = [
        self::ClientsRead, self::ClientsWrite, self::DocumentsRead, self::DocumentsLink, self::TasksRead, self::ArticlesRead, self::CalendarRead, self::InboxRead, self::ReportsRead,
    ];

    /** Every token carries this one; the endpoint asks for it. */
    public const BASE = 'mcp';

    public function label(): string
    {
        return match ($this) {
            self::ClientsRead => 'Read clients',
            self::ClientsWrite => 'Add and change clients',
            self::DocumentsRead => 'Read the list of documents',
            self::DocumentsLink => 'Link Google Docs',
            self::TasksRead => 'Read tasks',
            self::ArticlesRead => 'Read articles',
            self::CalendarRead => 'Read the editorial calendar',
            self::InboxRead => 'Read inbox messages',
            self::ReportsRead => 'Read performance reports',
            self::ClientSettingsRead => 'Read AI settings and competitors of clients',
            self::ClientSettingsWrite => 'Change AI settings and add competitors',
            self::DocumentsCreate => 'Make Google Docs from briefs and texts',
            self::TasksWrite => 'Add and change tasks',
            self::TimeLog => 'Read and log hours on tasks',
            self::ArticlesWrite => 'Write drafts of articles',
            self::CalendarWrite => 'Add and change calendar entries',
            self::ScoresRead => 'Read article scores',
            self::WritersRead => 'Read writers, without contact details or pay',
            self::KeywordsRead => 'Read keywords and keyword gaps',
            self::PromptsRead => 'Read the AI prompts (Super Admin)',
            self::LinksRead => 'Read link prospects and links obtained',
            self::LinksWrite => 'Record links obtained',
        };
    }

    /** The permission someone needs to put this on a token. Null: only a Super Admin. */
    public function permission(): ?string
    {
        return match ($this) {
            self::ClientsRead => 'workspace.clients.view',
            self::ClientsWrite => 'workspace.clients.update',
            self::DocumentsRead => 'operations.documents.view',
            self::DocumentsLink => 'operations.documents.link',
            self::TasksRead => 'operations.tasks.view',
            self::ArticlesRead => 'delivery.articles.view',
            self::CalendarRead => 'delivery.calendar.view',
            self::InboxRead => 'inbox.messages.view',
            self::ReportsRead => 'reporting.performance.view',
            self::ClientSettingsRead => 'operations.ai_config.view',
            self::ClientSettingsWrite => 'operations.ai_config.update',
            self::DocumentsCreate => 'delivery.workflow.manage',
            self::TasksWrite => 'operations.tasks.create',
            self::TimeLog => 'operations.tasks.view',
            self::ArticlesWrite => 'delivery.articles.edit',
            self::CalendarWrite => 'delivery.calendar.create',
            self::ScoresRead => 'delivery.scores.view',
            self::WritersRead => 'people.writers.view',
            self::KeywordsRead => 'reporting.performance.view',
            self::PromptsRead => null,
            self::LinksRead => 'operations.competitors.view',
            self::LinksWrite => 'operations.competitors.create',
        };
    }

    public function allowedFor(User $user, Workspace $workspace): bool
    {
        return $this->permission() ? $user->hasPermission($this->permission(), $workspace) : $user->isSuperAdmin();
    }

    public function ability(): string
    {
        return self::BASE.':'.$this->value;
    }

    /**
     * @param  list<string>  $abilities  as stored on the token
     * @return list<self>
     */
    public static function on(array $abilities): array
    {
        // Tokens from before scopes existed only say "mcp" (or everything). They keep what there was then; newer tools need a new token.
        if (in_array('*', $abilities, true) || $abilities === [self::BASE]) {
            return self::FIRST;
        }

        return array_values(array_filter(self::cases(), fn (self $scope) => in_array($scope->ability(), $abilities, true)));
    }
}
