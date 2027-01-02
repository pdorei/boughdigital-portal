<?php

use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\ArticleController;
use App\Http\Controllers\Api\ArticleScoreController;
use App\Http\Controllers\Api\ClientAiConfigController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\ClientIntegrationController;
use App\Http\Controllers\Api\CompetitorController;
use App\Http\Controllers\Api\ContentCalendarController;
use App\Http\Controllers\Api\ContentPillarController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\Features\ClientProfileController;
use App\Http\Controllers\Api\Features\DeliveryController;
use App\Http\Controllers\Api\Features\InboxController;
use App\Http\Controllers\Api\Features\LinkProspectController;
use App\Http\Controllers\Api\Features\MoneyController;
use App\Http\Controllers\Api\Features\NotificationController;
use App\Http\Controllers\Api\Features\OutreachController;
use App\Http\Controllers\Api\Features\PeopleController;
use App\Http\Controllers\Api\Features\PortalController;
use App\Http\Controllers\Api\Features\ReportBuilderController;
use App\Http\Controllers\Api\Features\ReportingController;
use App\Http\Controllers\Api\Features\SalesController;
use App\Http\Controllers\Api\Features\SiteCrawlController;
use App\Http\Controllers\Api\McpTokenController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TimeController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WorkspacePlatformController;
use Illuminate\Support\Facades\Route;

/*
| Portal API: consumed by the React portal with the browser session and CSRF
| token. It is not a token-authenticated external API. Machine clients use MCP
| (/mcp/{workspace}, Sanctum tokens); a future external REST API should live
| under its own versioned prefix with auth:sanctum and without the web group.
*/
Route::prefix('{workspace}/api')
    ->middleware(['web', 'auth', 'workspace.resolve', 'workspace.access'])
    ->name('workspace.api.')
    ->group(function (): void {
        Route::apiResource('clients', ClientController::class)->where(['client' => '[0-9]+']);

        Route::apiResource('clients.competitors', CompetitorController::class)->where(['client' => '[0-9]+', 'competitor' => '[0-9]+']);
        Route::controller(CompetitorController::class)->prefix('clients/{client}/competitors/{competitor}/logo')->whereNumber(['client', 'competitor'])->group(function (): void {
            Route::get('/', 'logo')->name('clients.competitors.logo');
            Route::post('/', 'uploadLogo')->name('clients.competitors.logo.store');
            Route::delete('/', 'removeLogo')->name('clients.competitors.logo.destroy');
        });

        Route::apiResource('clients.integrations', ClientIntegrationController::class)->where(['client' => '[0-9]+', 'integration' => '[0-9]+']);
        Route::post('clients/{client}/integrations/{integration}/sync', [ClientIntegrationController::class, 'sync'])->where(['client' => '[0-9]+', 'integration' => '[0-9]+'])->middleware('throttle:10,1,integrations.sync:')->name('clients.integrations.sync');
        Route::post('clients/{client}/integrations/{integration}/test', [ClientIntegrationController::class, 'test'])->where(['client' => '[0-9]+', 'integration' => '[0-9]+'])->middleware('throttle:10,1,integrations.test:')->name('clients.integrations.test');
        Route::get('clients/{client}/integrations/{integration}/history', [ClientIntegrationController::class, 'history'])->where(['client' => '[0-9]+', 'integration' => '[0-9]+'])->name('clients.integrations.history');
        Route::post('clients/{client}/integrations/{integration}/disconnect', [ClientIntegrationController::class, 'disconnect'])
            ->whereNumber(['client', 'integration'])
            ->name('clients.integrations.disconnect');

        Route::apiResource('clients.content-pillars', ContentPillarController::class)
            ->parameters(['content-pillars' => 'pillar'])
            ->where(['client' => '[0-9]+', 'pillar' => '[0-9]+']);
        Route::controller(ContentCalendarController::class)->prefix('clients/{client}/content-calendar-export')->whereNumber('client')->group(function (): void {
            Route::get('/', 'export')->middleware('throttle:20,1,calendar.export:')->name('clients.content-calendar.export');
            Route::post('google', 'exportToGoogle')->middleware('throttle:5,1,calendar.google:')->name('clients.content-calendar.google');
        });
        Route::post('clients/{client}/content-calendar/{entry}/release', [ContentCalendarController::class, 'release'])->whereNumber(['client', 'entry'])->name('clients.content-calendar.release');
        Route::apiResource('clients.content-calendar', ContentCalendarController::class)
            ->parameters(['content-calendar' => 'entry'])
            ->where(['client' => '[0-9]+', 'entry' => '[0-9]+']);
        Route::apiResource('clients.articles', ArticleController::class)->where(['client' => '[0-9]+', 'article' => '[0-9]+']);
        Route::apiResource('clients.articles.scores', ArticleScoreController::class)
            ->only(['index', 'store', 'show'])
            ->where(['client' => '[0-9]+', 'article' => '[0-9]+', 'score' => '[0-9]+']);

        Route::controller(ClientAiConfigController::class)->prefix('clients/{client}/ai-config')->whereNumber('client')->group(function (): void {
            Route::get('/', 'show')->name('clients.ai-config.show');
            Route::put('/', 'update')->name('clients.ai-config.update');
            Route::delete('/', 'destroy')->name('clients.ai-config.destroy');
        });

        Route::get('dashboard', DashboardController::class)->name('dashboard');
        Route::get('nav-badges', [WorkspacePlatformController::class, 'badges'])->name('features.nav-badges');
        Route::controller(WorkspacePlatformController::class)->prefix('platform')->name('platform.')->group(function (): void {
            Route::get('services', 'services')->name('services');
            Route::get('defaults', 'defaults')->name('defaults');
            Route::get('roles', 'roles')->name('roles');
            Route::get('prompts', 'prompts')->name('prompts');
        });
        Route::controller(McpTokenController::class)->prefix('mcp-tokens')->name('mcp-tokens.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('calls', 'calls')->name('calls');
            Route::post('/', 'store')->middleware('throttle:10,1,mcp-tokens.store:')->name('store');
            Route::delete('{token}', 'destroy')->whereNumber('token')->name('destroy');
        });
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/read', [NotificationController::class, 'read'])->name('notifications.read');

        // The last part of each throttle names its own counter; without it Laravel shares one counter per person across routes.
        // Portal 2027. Every service checks its own permission; Sales may call this group (see EnsureWorkspaceAccess).
        Route::name('features.')->whereNumber(['lead', 'file', 'cost', 'type', 'send', 'message', 'email', 'article', 'version', 'comment', 'client', 'entry', 'contact', 'access', 'document', 'writer', 'module', 'policy', 'source', 'invoice', 'keyword'])->group(function (): void {
            Route::controller(OutreachController::class)->prefix('sales')->name('sales.')->whereNumber(['template', 'address', 'profile', 'named'])->group(function (): void {
                Route::get('templates', 'templates')->name('templates');
                Route::post('templates', 'saveTemplate')->name('templates.store');
                Route::patch('templates/{template}', 'saveTemplate')->name('templates.update');
                Route::delete('templates/{template}', 'deleteTemplate')->name('templates.destroy');
                Route::post('templates/preview', 'preview')->middleware('throttle:60,1,sales.preview:')->name('templates.preview');
                Route::post('templates/test', 'test')->middleware('throttle:5,1,sales.test:')->name('templates.test');
                Route::post('leads/{lead}/check', 'check')->middleware('throttle:20,1,sales.check:')->name('leads.check');
                Route::get('blocked', 'blocked')->name('blocked');
                Route::post('blocked', 'block')->name('blocked.store');
                Route::delete('blocked/{address}', 'unblock')->name('blocked.destroy');
                Route::get('results', 'results')->name('results');
                Route::get('leads/export', 'export')->middleware('throttle:10,1,sales.export:')->name('leads.export');
                Route::get('named-clients', 'clients')->name('named-clients');
                Route::patch('named-clients/{named}', 'markClient')->name('named-clients.update');
                Route::delete('import-profiles/{profile}', 'deleteImportProfile')->name('import-profiles.destroy');
            });
            Route::controller(SalesController::class)->prefix('sales')->name('sales.')->group(function (): void {
                Route::get('leads', 'index')->name('leads');
                Route::post('leads', 'store')->name('leads.store');
                Route::get('overview', 'overview')->name('overview');
                Route::get('board', 'board')->name('board');
                Route::get('options', 'options')->name('options');
                Route::post('import', 'import')->middleware('throttle:20,1,sales.import:')->name('import');
                Route::post('types', 'saveType')->name('types.store');
                Route::patch('types/{type}', 'saveType')->name('types.update');
                Route::get('pipeline', 'pipeline')->name('pipeline');
                Route::get('schedule', 'schedule')->name('schedule');
                Route::patch('schedule', 'updateSchedule')->name('schedule.update');
                Route::post('schedule/pause', 'pause')->name('schedule.pause');
                Route::delete('sends/{send}', 'cancelSend')->name('sends.destroy');
                Route::patch('sends/{send}', 'rewriteSend')->name('sends.update');
                Route::get('sends/{send}/review', 'reviewSend')->name('sends.review');
                Route::post('sends/{send}/approve', 'approveSend')->name('sends.approve');
                Route::post('leads/{lead}/review', 'reviewText')->name('leads.review');
                Route::post('finder', 'finder')->middleware('throttle:10,1,finder:')->name('finder');
                Route::get('leads/{lead}', 'show')->name('leads.show');
                Route::patch('leads/{lead}', 'update')->name('leads.update');
                Route::delete('leads/{lead}', 'destroy')->name('leads.destroy');
                Route::post('leads/{lead}/reply', 'reply')->name('leads.reply');
                Route::post('leads/{lead}/convert', 'convert')->name('leads.convert');
                Route::post('leads/{lead}/sends', 'enqueue')->name('leads.sends');
                Route::post('leads/{lead}/draft', 'draft')->middleware('throttle:20,1,leads.draft:')->name('leads.draft');
                Route::post('leads/{lead}/proposal', 'queueProposal')->middleware('throttle:20,1,leads.proposal:')->name('leads.proposal');
                Route::put('leads/{lead}/proposal', 'saveProposal')->name('leads.proposal.update');
                Route::patch('leads/{lead}/proposal', 'publishProposal')->name('leads.proposal.publish');
            });
            Route::controller(InboxController::class)->group(function (): void {
                Route::get('inbox', 'index')->name('inbox');
                Route::post('inbox', 'store')->name('inbox.store');
                Route::get('inbox/{message}', 'show')->name('inbox.show');
                Route::get('message-files/{file}', 'file')->name('message-files.show');
                Route::get('inbox-owners', 'owners')->name('inbox.owners');
                Route::get('message-settings', 'settings')->name('message-settings');
                Route::put('message-settings', 'saveSettings')->name('message-settings.update');
                Route::post('inbox/{message}/media', 'media')->middleware('throttle:10,1,inbox.media:')->name('inbox.media');
                foreach (['confirm', 'decide', 'reassign', 'reply', 'close', 'link'] as $action) {
                    Route::post("inbox/{message}/$action", $action)->name("inbox.$action");
                }
                Route::get('outbox', 'outbox')->name('outbox');
                Route::post('outbox', 'compose')->name('outbox.store');
                Route::patch('outbox/{email}', 'editEmail')->name('outbox.update');
                Route::get('releases', 'releases')->name('releases');
                Route::post('releases/{release}/decision', 'decideRelease')->name('releases.decide');
                Route::post('outbox/{email}/approve-first', 'approveFirst')->name('outbox.approve-first');
                foreach (['approve', 'hold', 'send'] as $action) {
                    Route::post("outbox/{email}/$action", $action)->name("outbox.$action");
                }
            });
            Route::controller(DeliveryController::class)->prefix('delivery')->name('delivery.')->group(function (): void {
                Route::get('plan', 'plan')->name('plan');
                Route::get('uploads', 'uploads')->name('uploads');
                Route::get('mine', 'mine')->name('mine');
                Route::get('pieces', 'pieces')->name('pieces');
                Route::get('library', 'library')->name('library');
                Route::put('library/{article}/proposals/{proposal}', 'useExample')->whereNumber(['article', 'proposal'])->name('library.example');
                Route::get('weak-pieces', 'weak')->name('weak');
                Route::get('team', 'team')->name('team');
                Route::get('content-types', 'contentTypes')->name('content-types');
                Route::post('content-types', 'saveContentType')->name('content-types.store');
                Route::put('content-types/{type}', 'saveContentType')->where('type', '[a-z0-9_]+')->name('content-types.update');
                Route::get('worklist', 'worklist')->name('worklist');
                Route::get('generations/{generation}', 'generation')->whereNumber('generation')->name('generations.show');
                Route::post('clients/{client}/entries/{entry}/start', 'startEntry')->name('entries.start');
                Route::post('clients/{client}/entries/{entry}/brief', 'briefEntry')->middleware('throttle:20,1,entry-brief:')->name('entries.brief');
                Route::get('clients/{client}/plan', 'proposedPlan')->name('calendar.proposal');
                Route::post('clients/{client}/plan', 'requestPlan')->middleware('throttle:5,1,plan:')->name('calendar.propose');
                Route::post('clients/{client}/plan/accept', 'acceptPlan')->name('calendar.accept');
                Route::get('clients/{client}/calendar', 'calendar')->name('calendar');
                Route::get('clients/{client}/research', 'research')->name('research');
                Route::post('clients/{client}/calendar', 'planCalendar')->name('calendar.plan');
                Route::post('clients/{client}/calendar/keywords', 'planKeywords')->name('calendar.keywords');
                Route::prefix('articles/{article}')->group(function (): void {
                    Route::get('/', 'show')->name('show');
                    Route::put('/', 'save')->name('save');
                    Route::post('ticket', 'ticket')->middleware('throttle:60,1,collaboration:')->name('ticket');
                    Route::post('start', 'start')->name('start');
                    Route::patch('brief', 'brief')->name('brief');
                    Route::post('assign', 'assign')->name('assign');
                    Route::get('word', 'word')->name('word');
                    Route::get('match', 'match')->name('match');
                    Route::post('score', 'score')->name('score');
                    Route::post('checklist', 'check')->name('check');
                    Route::post('template', 'template')->name('template');
                    Route::post('comments', 'comment')->name('comments');
                    Route::post('comments/{comment}/resolve', 'resolveComment')->name('comments.resolve');
                    Route::post('versions/{version}/restore', 'restore')->name('restore');
                    Route::post('self-check', 'selfCheck')->middleware('throttle:10,1,suggest:')->name('self-check');
                    Route::post('generate/{kind}', 'generate')->whereIn('kind', ['brief', 'draft'])->middleware('throttle:10,1,generate:')->name('generate');
                    Route::post('posts', 'posts')->middleware('throttle:10,1,social-posts:')->name('posts');
                    Route::put('posts/dates', 'planPosts')->name('posts.dates');
                    Route::post('ai-score', 'aiScore')->middleware('throttle:10,1,ai-score:')->name('ai-score');
                    Route::post('brief-versions/{version}/restore', 'restoreBrief')->name('brief.restore');
                    Route::post('ask-client', 'askClient')->middleware('throttle:10,1,ask-client:')->name('ask-client');
                    Route::post('deliver', 'deliver')->middleware('throttle:10,1,deliver:')->name('deliver');
                    Route::post('google-doc/{kind}', 'googleDoc')->whereIn('kind', ['brief', 'draft'])->middleware('throttle:10,1,google-doc:')->name('google-doc');
                    Route::post('wordpress', 'wordpress')->middleware('throttle:10,1,wordpress:')->name('wordpress');
                    Route::post('actions/{action}', 'act')->where('action', '[a-z_]+')->name('act');
                });
            });
            Route::controller(ClientProfileController::class)->group(function (): void {
                Route::get('client-options', 'options')->name('clients.options');
                Route::get('client-figures', 'figures')->name('clients.figures');
                Route::prefix('clients/{client}/profile')->name('clients.profile.')->group(function (): void {
                    Route::get('/', 'show')->name('show');
                    Route::get('history', 'history')->name('history');
                    Route::put('background', 'saveBackground')->name('background');
                    Route::put('questionnaire', 'saveQuestionnaire')->name('questionnaire');
                    Route::post('questionnaire/document', 'questionnaireDocument')->middleware('throttle:10,1,questionnaire.document:')->name('questionnaire.document');
                    Route::post('contacts', 'saveContact')->name('contacts.store');
                    Route::patch('contacts/{contact}', 'saveContact')->name('contacts.update');
                    Route::delete('contacts/{contact}', 'deleteContact')->name('contacts.destroy');
                    Route::put('terms', 'saveTerms')->name('terms');
                    Route::put('type-prices/{type}', 'saveTypePrice')->where('type', '[a-z0-9_]+')->name('type-prices.update');
                    Route::delete('type-prices/{type}', 'deleteTypePrice')->where('type', '[a-z0-9_]+')->name('type-prices.destroy');
                    Route::get('satisfaction', 'satisfaction')->name('satisfaction');
                    Route::post('access', 'saveAccess')->name('access.store');
                    Route::patch('access/{access}', 'saveAccess')->name('access.update');
                    Route::post('access/{access}/reveal', 'revealAccess')->middleware('throttle:20,1,access.reveal:')->name('access.reveal');
                    Route::delete('access/{access}', 'deleteAccess')->name('access.destroy');
                    Route::post('access/{access}/chase', 'chaseAccess')->middleware('throttle:20,1,access.chase:')->name('access.chase');
                    Route::post('follow-up', 'followUp')->middleware('throttle:20,1,follow-up:')->name('follow-up');
                    Route::post('proposal', 'proposal')->middleware('throttle:20,1,clients.proposal:')->name('proposal');
                    Route::get('checklist', 'checklist')->name('checklist');
                    Route::post('checklist', 'addDocumentType')->name('checklist.store');
                    Route::put('checklist/{type}', 'updateDocumentType')->name('checklist.update');
                    Route::post('checklist/{type}/draft', 'draftDocument')->middleware('throttle:5,1,documents.draft:')->name('checklist.draft');
                    Route::post('checklist/{type}/document', 'saveDraftedDocument')->middleware('throttle:20,1,documents.save:')->name('checklist.document');
                    Route::post('checklist/{type}/verify', 'verifyDocumentType')->name('checklist.verify');
                    Route::patch('documents/{document}', 'classifyDocument')->name('documents');
                });
            });
            Route::controller(PeopleController::class)->prefix('people')->name('people.')->group(function (): void {
                Route::get('writers', 'writers')->name('writers');
                Route::get('writers/match', 'match')->name('writers.match');
                Route::get('writers/ranking', 'ranking')->name('writers.ranking');
                Route::post('writers/ranking', 'confirmRanking')->name('writers.ranking.confirm');
                Route::get('writers/{writer}', 'writer')->name('writers.show');
                Route::get('writers/{writer}/review', 'review')->name('writers.review');
                Route::get('writers/{writer}/review/draft', 'draftStep')->name('writers.review.draft');
                Route::post('writers/{writer}/review', 'addStep')->name('writers.review.store');
                Route::patch('writers/{writer}/review/{step}', 'changeStep')->whereNumber('step')->name('writers.review.update');
                Route::post('writers/{writer}/review/{step}/sent', 'stepSent')->whereNumber('step')->name('writers.review.sent');
                Route::patch('writers/{writer}', 'updateWriter')->name('writers.update');
                Route::get('me', 'own')->name('me');
                Route::put('me', 'savePreferences')->name('me.update');
                Route::get('training', 'modules')->name('training');
                Route::post('training', 'saveModule')->name('training.store');
                Route::get('training/{module}', 'module')->name('training.show');
                Route::put('training/{module}', 'saveModule')->name('training.update');
                Route::post('training-draft', 'draftModule')->middleware('throttle:5,1,training.draft:')->name('training.draft');
                Route::post('training/{module}/verify', 'verifyModule')->name('training.verify');
                Route::post('training/{module}/progress', 'trackModule')->name('training.progress');
                Route::post('training/{module}/submit', 'submitModule')->name('training.submit');
                Route::get('policies', 'policies')->name('policies');
                Route::post('policies', 'savePolicy')->name('policies.store');
                Route::put('policies/{policy}', 'savePolicy')->name('policies.update');
                Route::get('policies/{policy}/file', 'policyFile')->name('policies.file');
                Route::post('policies/{policy}/confirm', 'confirmPolicy')->name('policies.confirm');
                Route::post('policies/{policy}/decision', 'decidePolicy')->name('policies.decide');
                Route::get('news', 'news')->name('news');
                Route::post('news', 'addNews')->middleware('throttle:20,1,news.add:')->name('news.store');
                Route::delete('news/{item}', 'removeNews')->name('news.destroy');
                Route::post('news-pull', 'pullNews')->middleware('throttle:3,10,news.pull:')->name('news.pull');
                Route::post('sources', 'addSource')->name('sources.store');
                Route::delete('sources/{source}', 'removeSource')->name('sources.destroy');
            });
            Route::controller(MoneyController::class)->prefix('money')->name('money.')->group(function (): void {
                Route::get('invoices', 'invoices')->name('invoices');
                Route::post('invoices', 'save')->name('invoices.store');
                Route::post('invoice-drafts', 'draftNextMonth')->name('invoices.drafts');
                Route::get('invoices/{invoice}/document', 'document')->name('invoices.document');
                Route::get('invoices/{invoice}/word', 'word')->name('invoices.word');
                Route::get('invoices/{invoice}/pdf', 'pdf')->name('invoices.pdf');
                Route::get('invoice-checks', 'checks')->name('invoices.checks');
                Route::get('invoice-details', 'details')->name('invoices.details');
                Route::put('invoice-details', 'saveDetails')->name('invoices.details.update');
                Route::put('invoices/{invoice}', 'save')->name('invoices.update');
                Route::post('invoices/{invoice}/{action}', 'act')->whereIn('action', ['issue', 'void', 'remind', 'paid', 'xero'])->name('invoices.act');
                Route::get('revenue', 'revenue')->name('revenue');
                Route::get('rates', 'rates')->name('rates');
                Route::get('costs', 'costs')->name('costs');
                Route::post('costs', 'saveCost')->name('costs.store');
                Route::put('costs/{cost}', 'saveCost')->name('costs.update');
                Route::delete('costs/{cost}', 'deleteCost')->name('costs.destroy');
                Route::get('writer-invoices', 'writerInvoices')->name('writer-invoices');
                Route::post('writer-invoices/approve-matched', 'approveMatched')->name('writer-invoices.approve-matched');
                Route::get('writer-invoices/{invoice}/download', 'downloadWriterInvoice')->name('writer-invoices.download');
                Route::post('writer-invoices/{invoice}/{action}', 'reviewWriterInvoice')->whereIn('action', ['query', 'approve', 'xero'])->name('writer-invoices.review');
                Route::get('own-pay', 'ownPay')->name('own-pay');
                Route::post('own-pay', 'uploadOwnInvoice')->middleware('throttle:20,1,own-pay.store:')->name('own-pay.store');
            });
            Route::controller(ReportBuilderController::class)->prefix('reporting/clients/{client}/report')->name('reporting.report.')->whereNumber('client')->group(function (): void {
                Route::get('/', 'options')->name('options');
                Route::post('preview', 'preview')->middleware('throttle:30,1,report.preview:')->name('preview');
                Route::post('/', 'store')->middleware('throttle:10,1,report.save:')->name('store');
            });
            Route::controller(LinkProspectController::class)->prefix('links')->name('links.')->whereNumber(['prospect', 'link'])->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::put('{prospect}', 'update')->name('update');
                Route::delete('{prospect}', 'destroy')->name('destroy');
                Route::post('{prospect}/links', 'storeLink')->name('records.store');
                Route::delete('{prospect}/links/{link}', 'destroyLink')->name('records.destroy');
            });
            Route::controller(SiteCrawlController::class)->prefix('reporting/clients/{client}/crawls')->name('reporting.crawls.')->whereNumber(['client', 'crawl'])->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->middleware('throttle:10,1,crawls.upload:')->name('store');
                Route::get('{crawl}', 'show')->name('show');
                Route::get('{crawl}/pages', 'pages')->name('pages');
                Route::post('{crawl}/tasks', 'tasks')->middleware('throttle:20,1,crawls.tasks:')->name('tasks');
                Route::delete('{crawl}', 'destroy')->name('destroy');
            });
            Route::controller(ReportingController::class)->prefix('reporting')->name('reporting.')->group(function (): void {
                Route::get('agency', 'agency')->name('agency');
                Route::get('ai-costs', 'aiCosts')->name('ai-costs');
                Route::get('clients', 'clients')->name('clients');
                Route::get('surveys', 'surveys')->name('surveys');
                Route::put('weights', 'saveWeights')->name('weights');
                Route::prefix('clients/{client}')->group(function (): void {
                    Route::get('performance', 'performance')->name('performance');
                    Route::post('import', 'import')->middleware('throttle:20,1,positions.import:')->name('import');
                    Route::post('metrics', 'importMetrics')->middleware('throttle:20,1,metrics.import:')->name('metrics');
                    Route::post('gap', 'findGap')->middleware('throttle:5,1,keywords.gap:')->name('gap');
                    Route::post('semrush', 'readSemrush')->middleware('throttle:10,1,keywords.semrush:')->name('semrush');
                    Route::post('keywords', 'track')->name('keywords.store');
                    Route::patch('keywords/{keyword}', 'follow')->name('keywords.follow');
                    Route::delete('keywords/{keyword}', 'untrack')->name('keywords.destroy');
                    Route::post('survey', 'sendSurvey')->name('survey');
                    Route::post('review-request', 'requestReview')->name('review-request');
                    Route::post('reviews', 'addReview')->name('reviews.store');
                });
            });
        });

        // Client portal: Client accounts only, each limited to the clients granted to them.
        Route::controller(PortalController::class)->prefix('portal')->name('portal.')->whereNumber(['article', 'document'])->group(function (): void {
            Route::get('overview', 'overview')->name('overview');
            Route::post('keywords', 'chooseKeyword')->middleware('throttle:60,1,portal.keywords:')->name('keywords');
            Route::get('content', 'content')->name('content');
            Route::get('content/{article}', 'piece')->name('content.show');
            Route::post('content/{article}/decision', 'decide')->name('content.decide');
            Route::get('plan', 'plan')->name('plan');
            Route::get('requests', 'requests')->name('requests');
            Route::post('requests', 'createRequest')->middleware('throttle:20,1,requests.store:')->name('requests.store');
            Route::get('ask', 'history')->name('ask');
            Route::post('ask', 'ask')->middleware('throttle:10,1,ask.store:')->name('ask.store');
            Route::get('survey', 'survey')->name('survey');
            Route::post('survey', 'respond')->name('survey.store');
            Route::get('reports', 'reports')->name('reports');
            Route::get('reports/{document}', 'download')->name('reports.show');
            Route::post('documents', 'upload')->middleware('throttle:20,1,portal.documents:')->name('documents.store');
            Route::get('questionnaire', 'questionnaire')->name('questionnaire');
            Route::put('questionnaire', 'answerQuestionnaire')->middleware('throttle:20,1,portal.questionnaire:')->name('questionnaire.update');
        });

        Route::apiResource('tasks', TaskController::class)->where(['task' => '[0-9]+']);
        Route::controller(TimeController::class)->whereNumber(['task', 'entry', 'category'])->group(function (): void {
            Route::get('time-entries', 'index')->name('time-entries.index');
            Route::get('time-totals', 'totals')->name('time-totals');
            Route::post('tasks/{task}/time', 'store')->name('time-entries.store');
            Route::patch('time-entries/{entry}', 'update')->name('time-entries.update');
            Route::delete('time-entries/{entry}', 'destroy')->name('time-entries.destroy');
            Route::get('task-categories', 'categories')->name('task-categories.index');
            Route::post('task-categories', 'saveCategory')->name('task-categories.store');
            Route::patch('task-categories/{category}', 'saveCategory')->name('task-categories.update');
            Route::delete('task-categories/{category}', 'deleteCategory')->name('task-categories.destroy');
        });
        Route::patch('tasks/{task}/status', [TaskController::class, 'updateStatus'])->whereNumber('task')->name('tasks.status');

        Route::apiResource('documents', DocumentController::class)->where(['document' => '[0-9]+']);
        Route::get('documents/{document}/download', [DocumentController::class, 'download'])->whereNumber('document')->name('documents.download');

        Route::get('activity', [ActivityController::class, 'index'])->name('activity.index');

        Route::apiResource('users', UserController::class)->except('destroy')->where(['user' => '[0-9]+']);
        Route::post('users/{user}/activate', [UserController::class, 'activate'])->whereNumber('user')->name('users.activate');
        Route::post('users/{user}/invite', [UserController::class, 'invite'])->whereNumber('user')->middleware('throttle:10,1,users.invite:')->name('users.invite');
        Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->whereNumber('user')->name('users.deactivate');
        Route::delete('users/{user}/membership', [UserController::class, 'removeFromWorkspace'])->whereNumber('user')->name('users.remove');
    });
