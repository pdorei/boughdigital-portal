<?php

use App\Http\Controllers\Admin\Api\DatabaseController;
use App\Http\Controllers\Admin\Api\NavBadgeController;
use App\Http\Controllers\Admin\Api\OperationsController;
use App\Http\Controllers\Admin\Api\PlatformConnectionController;
use App\Http\Controllers\Admin\Api\PlatformController;
use App\Http\Controllers\Admin\Api\PortalDefaultsController;
use App\Http\Controllers\Admin\Api\QueueController;
use App\Http\Controllers\Admin\Api\RetentionController;
use App\Http\Controllers\Admin\Api\RolePermissionController;
use App\Http\Controllers\Admin\Api\StorageSettingsController;
use App\Http\Controllers\Admin\Api\Upwork\UpworkCapabilityController;
use App\Http\Controllers\Admin\Api\Upwork\UpworkCategoryController;
use App\Http\Controllers\Admin\Api\Upwork\UpworkCheckController;
use App\Http\Controllers\Admin\Api\Upwork\UpworkJobController;
use App\Http\Controllers\Admin\Api\Upwork\UpworkOverviewController;
use App\Http\Controllers\Admin\Api\Upwork\UpworkProfileController;
use App\Http\Controllers\Admin\Api\Upwork\UpworkProposalController;
use App\Http\Controllers\Admin\Api\UpworkSettingsController;
use App\Http\Controllers\Admin\Api\UserController as AdminUserController;
use App\Http\Controllers\Admin\Api\WorkspaceController;
use App\Http\Controllers\Admin\ServiceConnectionController;
use App\Http\Controllers\Admin\UpworkOAuthController;
use App\Http\Controllers\Api\McpTokenController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\GoogleSignInController;
use App\Http\Controllers\Auth\MagicLinkController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\Pages\AdminPageController;
use App\Http\Controllers\Pages\UpworkPageController;
use App\Http\Controllers\Pages\WorkspacePageController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Public\ProposalPageController;
use App\Http\Controllers\Public\WhatsAppWebhookController;
use App\Http\Controllers\UserDateTimePreferenceController;
use App\Http\Controllers\WorkspaceDateTimePreferenceController;
use App\Support\Routing\WorkspaceFeatures;
use Illuminate\Support\Facades\Route;

Route::get('/', [AuthenticatedSessionController::class, 'home']);

Route::get('/choose-workspace', [AuthenticatedSessionController::class, 'choose'])->middleware('auth');
Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');

Route::middleware('guest')->group(function (): void {
    Route::post('/login', [AuthenticatedSessionController::class, 'store']);

    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])->middleware('throttle:6,1')->name('password.email');

    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])->middleware('throttle:6,1')->name('password.store');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/two-factor-challenge', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('/two-factor-challenge', [TwoFactorController::class, 'verify'])->middleware('throttle:20,1,two-factor.verify:')->name('two-factor.verify');
    Route::get('/client-login', [MagicLinkController::class, 'create'])->name('magic-link.create');
    Route::post('/client-login', [MagicLinkController::class, 'store'])->middleware('throttle:5,1,magic-link.store:')->name('magic-link.store');
    Route::get('/client-login/{token}', [MagicLinkController::class, 'show'])->name('magic-link.show');
    Route::post('/client-login/confirm', [MagicLinkController::class, 'consume'])->middleware('throttle:10,1,magic-link.consume:')->name('magic-link.consume');
    Route::get('/auth/google', [GoogleSignInController::class, 'redirect'])->name('google.redirect');
    Route::get('/auth/google/callback', [GoogleSignInController::class, 'callback'])->middleware('throttle:20,1,google.callback:')->name('google.callback');
});

Route::middleware('auth')->prefix('two-factor')->name('two-factor.')->controller(TwoFactorController::class)->group(function (): void {
    Route::get('/', 'settings')->name('settings');
    Route::post('/', 'begin')->middleware('throttle:10,1,two-factor.begin:')->name('begin');
    Route::post('/confirm', 'confirm')->middleware('throttle:10,1,two-factor.confirm:')->name('confirm');
    Route::post('/recovery-codes', 'recoveryCodes')->middleware('throttle:10,1,two-factor.codes:')->name('codes');
    Route::delete('/', 'disable')->middleware('throttle:10,1,two-factor.disable:')->name('disable');
});

// Pages for people without an account.
Route::get('/p/{slug}', [ProposalPageController::class, 'show'])->where('slug', '[a-z0-9-]+')->middleware('throttle:60,1,proposal.show:')->name('proposal.show');
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->middleware('throttle:30,1,whatsapp.verify:')->name('webhooks.whatsapp');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:600,1,whatsapp:')->name('webhooks.whatsapp.receive');
Route::get('/unsubscribe', [ProposalPageController::class, 'unsubscribe'])->middleware('throttle:30,1,unsubscribe:')->name('unsubscribe');
Route::post('/unsubscribe', [ProposalPageController::class, 'confirmUnsubscribe'])->middleware('throttle:30,1,unsubscribe.confirm:')->name('unsubscribe.confirm');

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::prefix('admin')
    ->middleware(['auth', 'can:create,App\Models\Workspace', 'admin.migrations'])
    ->group(function (): void {
        Route::redirect('/', '/admin/dashboard');
        Route::middleware('can:manage-roles')->group(function (): void {
            Route::get('/roles', [AdminPageController::class, 'page'])->defaults('page', 'roles')->name('admin.roles');
            Route::get('/api/roles/{role}', [RolePermissionController::class, 'show']);
            Route::put('/api/roles/{role}', [RolePermissionController::class, 'update']);
            Route::post('/api/roles/{role}/reset', [RolePermissionController::class, 'reset']);
        });

        foreach (['dashboard', 'sales', 'inbox', 'action-plans', 'accounting', 'workspaces', 'users', 'clients', 'documents', 'tasks', 'activity', 'integrations', 'mcp', 'system', 'profile'] as $page) {
            Route::get("/{$page}", [AdminPageController::class, 'page'])->defaults('page', $page)->name("admin.{$page}");
        }

        // Global settings (file storage) and platform connections (Upwork OAuth, Claude key).
        Route::get('/settings', [AdminPageController::class, 'page'])->defaults('page', 'settings')
            ->middleware('can:manage-platform-settings')->name('admin.settings');
        Route::redirect('/settings/storage', '/admin/settings')->name('admin.settings.storage');
        Route::get('/connections', [AdminPageController::class, 'page'])->defaults('page', 'connections')
            ->middleware('can:manage-platform-settings')->name('admin.connections');

        // Upwork proposal automation (Super Admin only, no workspace).
        Route::middleware('can:manage-upwork')->group(function (): void {
            Route::redirect('/upwork', '/admin/upwork/overview');
            Route::redirect('/upwork/configuration', '/admin/upwork/automation');
            Route::get('/upwork/{page}', [UpworkPageController::class, 'page'])
                ->whereIn('page', ['overview', 'review', 'proposals', 'jobs', 'categories', 'profile', 'automation'])
                ->name('admin.upwork.page');

            Route::get('/api/nav-badges', NavBadgeController::class)->name('admin.api.nav-badges');

            Route::prefix('/api/upwork')->name('admin.api.upwork.')->group(function (): void {
                Route::get('/overview', [UpworkOverviewController::class, 'show'])->name('overview');
                Route::get('/mode', [UpworkOverviewController::class, 'mode'])->name('mode');
                Route::post('/runs', [UpworkOverviewController::class, 'run'])->middleware('throttle:6,1')->name('runs.store');

                Route::controller(UpworkCapabilityController::class)->middleware('throttle:10,1,upwork.reads:')->group(function (): void {
                    Route::post('/reads/{name}/check', 'check')->name('reads.check');
                    Route::post('/reads/{name}', 'read')->name('reads.run');
                    Route::post('/proposals/{upworkProposal}/messages', 'messages')->whereNumber('upworkProposal')->name('proposals.messages');
                });

                Route::get('/checks/preview', [UpworkCheckController::class, 'preview'])->name('checks.preview');
                Route::post('/checks', [UpworkCheckController::class, 'store'])->middleware('throttle:6,1')->name('checks.store');
                Route::get('/checks/{run}', [UpworkCheckController::class, 'show'])->whereNumber('run')->name('checks.show');

                Route::get('/categories', [UpworkCategoryController::class, 'index'])->name('categories.index');
                Route::post('/categories', [UpworkCategoryController::class, 'store'])->name('categories.store');
                Route::patch('/categories/{upworkCategory}', [UpworkCategoryController::class, 'update'])->whereNumber('upworkCategory')->name('categories.update');
                Route::delete('/categories/{upworkCategory}', [UpworkCategoryController::class, 'destroy'])->whereNumber('upworkCategory')->name('categories.destroy');

                Route::get('/profile', [UpworkProfileController::class, 'show'])->name('profile.show');
                Route::patch('/profile', [UpworkProfileController::class, 'update'])->name('profile.update');
                Route::post('/samples', [UpworkProfileController::class, 'storeSample'])->name('samples.store');
                Route::post('/samples/{upworkSample}', [UpworkProfileController::class, 'updateSample'])->whereNumber('upworkSample')->name('samples.update');
                Route::delete('/samples/{upworkSample}', [UpworkProfileController::class, 'destroySample'])->whereNumber('upworkSample')->name('samples.destroy');
                Route::get('/samples/{upworkSample}/download', [UpworkProfileController::class, 'downloadSample'])->whereNumber('upworkSample')->name('samples.download');

                Route::get('/jobs', [UpworkJobController::class, 'index'])->name('jobs.index');
                Route::get('/jobs/{upworkJob}', [UpworkJobController::class, 'show'])->whereNumber('upworkJob')->name('jobs.show');
                Route::post('/jobs/{upworkJob}/review', [UpworkJobController::class, 'review'])->whereNumber('upworkJob')->name('jobs.review');
                Route::post('/jobs/{upworkJob}/send-to-review', [UpworkJobController::class, 'sendToReview'])->whereNumber('upworkJob')->name('jobs.send-to-review');
                Route::post('/jobs/{upworkJob}/draft-proposal', [UpworkJobController::class, 'draftProposal'])->whereNumber('upworkJob')->name('jobs.draft-proposal');

                Route::get('/proposals', [UpworkProposalController::class, 'index'])->name('proposals.index');
                Route::get('/proposals/{upworkProposal}', [UpworkProposalController::class, 'show'])->whereNumber('upworkProposal')->name('proposals.show');
                Route::patch('/proposals/{upworkProposal}', [UpworkProposalController::class, 'update'])->whereNumber('upworkProposal')->name('proposals.update');
                Route::post('/proposals/{upworkProposal}/approve', [UpworkProposalController::class, 'approve'])->whereNumber('upworkProposal')->name('proposals.approve');
                Route::post('/proposals/{upworkProposal}/reject', [UpworkProposalController::class, 'reject'])->whereNumber('upworkProposal')->name('proposals.reject');
                Route::post('/proposals/{upworkProposal}/sent', [UpworkProposalController::class, 'markSent'])->whereNumber('upworkProposal')->name('proposals.sent');
                Route::post('/proposals/{upworkProposal}/resolve-submission', [UpworkProposalController::class, 'resolveSubmission'])->whereNumber('upworkProposal')->name('proposals.resolve-submission');
                Route::post('/proposals/{upworkProposal}/lead', [UpworkProposalController::class, 'addLead'])->whereNumber('upworkProposal')->name('proposals.lead');
                // Apply: a single-use token first, then the person's confirmation (see UpworkApplyService).
                Route::post('/proposals/{upworkProposal}/apply-token', [UpworkProposalController::class, 'applyToken'])->whereNumber('upworkProposal')->middleware('throttle:10,1')->name('proposals.apply-token');
                Route::post('/proposals/{upworkProposal}/apply', [UpworkProposalController::class, 'apply'])->whereNumber('upworkProposal')->middleware('throttle:6,1')->name('proposals.apply');
            });
        });

        Route::middleware('can:manage-platform-settings')->group(function (): void {
            Route::get('/upwork/oauth/connect', [UpworkOAuthController::class, 'connect'])->name('admin.upwork.oauth.connect');
            Route::get('/upwork/oauth/callback', [UpworkOAuthController::class, 'callback'])->name('admin.upwork.oauth.callback');

            Route::get('/api/settings/upwork', [UpworkSettingsController::class, 'show'])->name('admin.api.settings.upwork.show');
            Route::patch('/api/settings/upwork', [UpworkSettingsController::class, 'update'])->name('admin.api.settings.upwork.update');
            Route::get('/api/connections', [PlatformConnectionController::class, 'index'])->name('admin.api.connections.index');
            Route::patch('/api/connections/anthropic', [PlatformConnectionController::class, 'updateAnthropic'])->name('admin.api.connections.anthropic');
            Route::patch('/api/connections/upwork/app', [PlatformConnectionController::class, 'updateUpworkApp'])->name('admin.api.connections.upwork.app');
            Route::post('/api/connections/upwork/schema-check', [PlatformConnectionController::class, 'checkUpworkSchema'])
                ->middleware('throttle:3,1')
                ->name('admin.api.connections.upwork.schema-check');
            Route::post('/api/connections/upwork/test', [PlatformConnectionController::class, 'testUpwork'])
                ->middleware('throttle:6,1')
                ->name('admin.api.connections.upwork.test');
            Route::post('/api/connections/upwork/permissions', [PlatformConnectionController::class, 'checkUpworkPermissions'])
                ->middleware('throttle:3,1,connections.upwork-permissions:')
                ->name('admin.api.connections.upwork.permissions');
            Route::patch('/api/connections/{provider}', [PlatformConnectionController::class, 'updateService'])->whereIn('provider', ['google', 'xero', 'whatsapp', 'google_places', 'semrush', 'slack'])->name('admin.api.connections.service');
            Route::post('/api/connections/{provider}/test', [PlatformConnectionController::class, 'test'])->whereIn('provider', ['anthropic', 'google', 'xero', 'whatsapp', 'google_places', 'semrush', 'mail', 'storage'])->middleware('throttle:10,1,connections.test:')->name('admin.api.connections.test');
            Route::post('/api/connections/{provider}/sync', [PlatformConnectionController::class, 'retry'])->whereIn('provider', ['google', 'xero', 'semrush'])->middleware('throttle:6,1,connections.sync:')->name('admin.api.connections.sync');
            Route::get('/api/connections/{provider}/history', [PlatformConnectionController::class, 'history'])->whereIn('provider', ['upwork', 'anthropic', 'google', 'xero', 'whatsapp', 'google_places', 'semrush', 'slack', 'mail', 'storage'])->name('admin.api.connections.history');
            Route::get('/connections/{provider}/connect', [ServiceConnectionController::class, 'connect'])->whereIn('provider', ['google', 'xero'])->name('admin.connections.connect');
            Route::get('/connections/{provider}/callback', [ServiceConnectionController::class, 'callback'])->whereIn('provider', ['google', 'xero'])->name('admin.connections.callback');
            Route::post('/api/connections/{provider}/disconnect', [PlatformConnectionController::class, 'disconnect'])
                ->whereIn('provider', ['upwork', 'anthropic', 'google', 'xero', 'whatsapp', 'google_places', 'semrush', 'slack'])
                ->name('admin.api.connections.disconnect');
        });
        Route::middleware('can:manage-platform-settings')->group(function (): void {
            Route::get('/operations', [AdminPageController::class, 'page'])->defaults('page', 'operations')->name('admin.operations');
            Route::prefix('/api/operations')->name('admin.api.operations.')->controller(OperationsController::class)->group(function (): void {
                Route::get('/prompts', 'prompts')->name('prompts');
                Route::put('/prompts/{key}', 'savePrompt')->name('prompts.update');
                Route::post('/prompts/{key}/verify', 'verifyPrompt')->name('prompts.verify');
                Route::post('/prompts/{key}/versions/{version}/restore', 'restorePrompt')->whereNumber('version')->name('prompts.restore');
                Route::get('/rates', 'rates')->name('rates');
                Route::post('/rates', 'saveRate')->name('rates.store');
                Route::get('/services', 'services')->name('services');
            });
            Route::prefix('/api/retention')->name('admin.api.retention.')->controller(RetentionController::class)->group(function (): void {
                Route::get('/', 'show')->name('show');
                Route::put('/{provider}', 'update')->whereIn('provider', ['upwork', 'semrush'])->name('update');
                Route::post('/{provider}/preview', 'preview')->whereIn('provider', ['upwork', 'semrush'])->name('preview');
                Route::post('/{provider}/remove', 'remove')->whereIn('provider', ['upwork', 'semrush'])->name('remove');
            });
        });
        // Admin › Database: migrations and seeders (Super Admin only, see DatabaseMaintenanceService).
        Route::get('/database', [AdminPageController::class, 'page'])->defaults('page', 'database')->middleware('can:manage-database')->name('admin.database');

        Route::get('/workspaces/create', [AdminPageController::class, 'createWorkspace'])->name('admin.workspaces.create');
        Route::get('/workspaces/{workspace}', [AdminPageController::class, 'showWorkspace'])->name('admin.workspaces.show');
        Route::get('/workspaces/{workspace}/edit', [AdminPageController::class, 'editWorkspace'])->name('admin.workspaces.edit');
        Route::get('/users/create', [AdminPageController::class, 'createUser'])->name('admin.users.create');
        Route::get('/users/{user}', [AdminPageController::class, 'showUser'])->name('admin.users.show');
        Route::get('/users/{user}/edit', [AdminPageController::class, 'editUser'])->name('admin.users.edit');

        Route::apiResource('/api/workspaces', WorkspaceController::class)->names('admin.api.workspaces');
        Route::post('/api/workspaces/{workspace}/activate', [WorkspaceController::class, 'activate'])->name('admin.api.workspaces.activate');
        Route::post('/api/workspaces/{workspace}/deactivate', [WorkspaceController::class, 'deactivate'])->name('admin.api.workspaces.deactivate');
        Route::controller(QueueController::class)->prefix('/api/queue')->name('admin.api.queue.')->group(function (): void {
            Route::get('/', 'show')->name('show');
            Route::post('/failed/{uuid}/retry', 'retry')->whereUuid('uuid')->middleware('throttle:30,1,queue.retry:')->name('retry');
            Route::delete('/failed/{uuid}', 'destroy')->whereUuid('uuid')->name('forget');
        });
        Route::apiResource('/api/users', AdminUserController::class)->names('admin.api.users');
        Route::post('/api/users/{user}/activate', [AdminUserController::class, 'activate'])->name('admin.api.users.activate');
        Route::post('/api/users/{user}/invite', [AdminUserController::class, 'invite'])->middleware('throttle:10,1,users.invite:')->name('admin.api.users.invite');
        Route::post('/api/users/{user}/deactivate', [AdminUserController::class, 'deactivate'])->name('admin.api.users.deactivate');
        Route::post('/api/users/{user}/two-factor/reset', [AdminUserController::class, 'resetTwoFactor'])->middleware('throttle:10,1,two-factor.reset:')->name('admin.api.users.two-factor.reset');
        Route::get('/api/clients', [PlatformController::class, 'clients'])->name('admin.api.clients');
        Route::get('/api/documents', [PlatformController::class, 'documents'])->name('admin.api.documents');
        Route::get('/api/tasks', [PlatformController::class, 'tasks'])->name('admin.api.tasks');
        Route::get('/api/integrations', [PlatformController::class, 'integrations'])->name('admin.api.integrations');
        Route::get('/api/mcp', [PlatformController::class, 'mcp'])->name('admin.api.mcp');
        Route::get('/api/mcp-calls', [McpTokenController::class, 'platformCalls'])->name('admin.api.mcp-calls');
        Route::get('/api/mcp-tokens', [McpTokenController::class, 'platform'])->name('admin.api.mcp-tokens.index');
        Route::delete('/api/mcp-tokens/{token}', [McpTokenController::class, 'platformDestroy'])->whereNumber('token')->name('admin.api.mcp-tokens.destroy');
        Route::get('/api/activity', [PlatformController::class, 'activity'])->name('admin.api.activity');
        Route::get('/api/portal-defaults', [PortalDefaultsController::class, 'show'])->name('admin.api.portal-defaults.show');
        Route::put('/api/portal-defaults', [PortalDefaultsController::class, 'update'])->name('admin.api.portal-defaults.update');
        Route::get('/api/portal-sender', [PortalDefaultsController::class, 'sender'])->name('admin.api.portal-sender.show');
        Route::put('/api/portal-sender', [PortalDefaultsController::class, 'saveSender'])->name('admin.api.portal-sender.update');
        Route::get('/api/storage-settings', [StorageSettingsController::class, 'show'])->name('admin.api.storage-settings.show');
        Route::patch('/api/storage-settings', [StorageSettingsController::class, 'update'])->name('admin.api.storage-settings.update');
        Route::post('/api/storage-settings/test', [StorageSettingsController::class, 'test'])->name('admin.api.storage-settings.test');

        Route::middleware('can:manage-database')->controller(DatabaseController::class)->group(function (): void {
            Route::get('/api/database', 'show')->name('admin.api.database.show');
            Route::post('/api/database/migrate', 'migrate')->name('admin.api.database.migrate');
            Route::post('/api/database/rollback', 'rollback')->name('admin.api.database.rollback');
            Route::post('/api/database/rollback-migration', 'rollbackMigration')->name('admin.api.database.rollback-migration');
            Route::post('/api/database/seed', 'seed')->name('admin.api.database.seed');
        });

        Route::post('/profile', [ProfileController::class, 'update'])->middleware('throttle:20,1,profile.update:')->name('admin.profile.update');
        Route::post('/profile/date-time', [UserDateTimePreferenceController::class, 'update'])->name('admin.profile.date-time');
        Route::get('/profile/notifications', [ProfileController::class, 'notificationChoices'])->name('admin.profile.notification-choices');
        Route::post('/profile/notifications', [ProfileController::class, 'notifications'])->name('admin.profile.notifications');
        Route::post('/password', [ProfileController::class, 'password'])->middleware('throttle:6,1,profile.password:')->name('admin.password.update');
    });

Route::prefix('{workspace}')
    ->middleware(['auth', 'workspace.resolve', 'workspace.access'])
    ->name('workspace.')
    ->controller(WorkspacePageController::class)
    ->group(function (): void {
        Route::get('dashboard', 'dashboard')->name('dashboard');
        Route::get('clients', 'clients')->name('clients');
        Route::get('clients/create', 'createClient')->name('clients.create');
        Route::get('clients/{client}', 'showClient')->name('clients.show');
        Route::get('clients/{client}/edit', 'editClient')->name('clients.edit');
        Route::get('clients/{client}/articles/create', 'createArticle')->name('articles.create');
        Route::get('clients/{client}/articles/{article}', 'showArticle')->whereNumber('article')->name('articles.show');
        Route::get('clients/{client}/articles/{article}/edit', 'editArticle')->whereNumber('article')->name('articles.edit');
        Route::get('tasks', 'tasks')->name('tasks');
        Route::get('documents', 'documents')->name('documents');
        Route::get('activity', 'activity')->name('activity');
        Route::get('team', 'team')->name('team');
        Route::get('team/create', 'createMember')->name('team.create');
        Route::get('team/{user}', 'showMember')->whereNumber('user')->name('team.show');
        Route::get('team/{user}/edit', 'editMember')->whereNumber('user')->name('team.edit');
        Route::get('settings', 'settings')->name('settings');
        Route::get('profile', 'profile')->name('profile');
        foreach (array_keys(WorkspaceFeatures::STAFF) as $page) {
            Route::get($page, 'feature')->defaults('page', $page)->name("features.$page");
        }
        Route::get('editor/{article}', 'editor')->whereNumber('article')->name('features.editor');
        foreach (array_keys(WorkspaceFeatures::CLIENT) as $page) {
            Route::get($page, 'feature')->defaults('page', $page)->name("portal.$page");
        }
        // Addresses from before these modules had their own pages.
        Route::get('{module}', 'moved')->whereIn('module', ['content', 'seo', 'outreach', 'reports'])->name('moved');

        Route::post('settings/date-time', [WorkspaceDateTimePreferenceController::class, 'update'])->name('settings.date-time');
        Route::post('profile', [ProfileController::class, 'update'])->middleware('throttle:20,1,profile.update:')->name('profile.update');
        Route::post('profile/date-time', [UserDateTimePreferenceController::class, 'update'])->name('profile.date-time');
        Route::get('profile/notifications', [ProfileController::class, 'notificationChoices'])->name('profile.notification-choices');
        Route::post('profile/notifications', [ProfileController::class, 'notifications'])->name('profile.notifications');
        Route::post('password', [ProfileController::class, 'password'])->middleware('throttle:6,1,profile.password:')->name('password.update');
    });
