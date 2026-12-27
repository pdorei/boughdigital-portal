<?php

namespace App\Mcp\Servers;

use App\Mcp\Methods\RecordedCallTool;
use App\Mcp\Tools\Clients\AddClientCompetitor;
use App\Mcp\Tools\Clients\CreateClient;
use App\Mcp\Tools\Clients\GetClient;
use App\Mcp\Tools\Clients\GetClientAiSettings;
use App\Mcp\Tools\Clients\GetClientOverview;
use App\Mcp\Tools\Clients\ListClients;
use App\Mcp\Tools\Clients\ListCompetitors;
use App\Mcp\Tools\Clients\SearchClients;
use App\Mcp\Tools\Clients\SetClientAiConfig;
use App\Mcp\Tools\Clients\UpdateClient;
use App\Mcp\Tools\Content\CreateArticle;
use App\Mcp\Tools\Content\CreateCalendarEntry;
use App\Mcp\Tools\Content\GetArticle;
use App\Mcp\Tools\Content\GetArticleScores;
use App\Mcp\Tools\Content\ListArticles;
use App\Mcp\Tools\Content\ListCalendar;
use App\Mcp\Tools\Content\SaveArticleDraft;
use App\Mcp\Tools\Content\UpdateCalendarEntry;
use App\Mcp\Tools\Documents\CreateGoogleDoc;
use App\Mcp\Tools\Documents\GetDocument;
use App\Mcp\Tools\Documents\LinkGoogleDoc;
use App\Mcp\Tools\Documents\ListClientDocuments;
use App\Mcp\Tools\Documents\SearchDocuments;
use App\Mcp\Tools\Inbox\ListInboxMessages;
use App\Mcp\Tools\Links\AddLinkRecord;
use App\Mcp\Tools\Links\SearchLinkProspects;
use App\Mcp\Tools\People\ListWriters;
use App\Mcp\Tools\People\SuggestWriter;
use App\Mcp\Tools\Reports\GetKeywordGaps;
use App\Mcp\Tools\Reports\GetPerformanceReport;
use App\Mcp\Tools\Reports\ListKeywords;
use App\Mcp\Tools\Reports\ListPrompts;
use App\Mcp\Tools\Tasks\CreateTask;
use App\Mcp\Tools\Tasks\GetTimeTotals;
use App\Mcp\Tools\Tasks\ListTasks;
use App\Mcp\Tools\Tasks\LogTime;
use App\Mcp\Tools\Tasks\UpdateTask;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Bough Digital Workspace')]
#[Version('0.3.0')]
#[Instructions('Workspace-scoped tools for Bough Digital. Every request is authenticated, workspace-resolved, authorized, and routed through Laravel services.')]
class WorkspaceServer extends Server
{
    public const TOOLS = [
        ListClients::class,
        SearchClients::class,
        GetClient::class,
        CreateClient::class,
        UpdateClient::class,
        ListClientDocuments::class,
        LinkGoogleDoc::class,
        ListTasks::class,
        ListArticles::class,
        GetArticle::class,
        ListCalendar::class,
        ListInboxMessages::class,
        GetPerformanceReport::class,
        GetClientOverview::class,
        GetClientAiSettings::class,
        SetClientAiConfig::class,
        ListCompetitors::class,
        AddClientCompetitor::class,
        SearchDocuments::class,
        GetDocument::class,
        CreateGoogleDoc::class,
        CreateTask::class,
        UpdateTask::class,
        LogTime::class,
        GetTimeTotals::class,
        CreateArticle::class,
        SaveArticleDraft::class,
        GetArticleScores::class,
        CreateCalendarEntry::class,
        UpdateCalendarEntry::class,
        ListWriters::class,
        SuggestWriter::class,
        ListKeywords::class,
        GetKeywordGaps::class,
        ListPrompts::class,
        SearchLinkProspects::class,
        AddLinkRecord::class,
    ];

    protected array $tools = self::TOOLS;

    protected function boot(): void
    {
        $this->addMethod('tools/call', RecordedCallTool::class);
    }
}
