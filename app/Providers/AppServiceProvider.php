<?php

namespace App\Providers;

use App\Contracts\RunsInWorkspace;
use App\Contracts\RunsOnPlatform;
use App\Database\ContextualPostgresConnection;
use App\Models\Article;
use App\Models\Client;
use App\Models\ClientAiConfig;
use App\Models\ClientCompetitor;
use App\Models\ClientDocument;
use App\Models\ClientIntegration;
use App\Models\ContentCalendarEntry;
use App\Models\ContentPillar;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\ArticlePolicy;
use App\Policies\ClientAiConfigPolicy;
use App\Policies\ClientCompetitorPolicy;
use App\Policies\ClientDocumentPolicy;
use App\Policies\ClientIntegrationPolicy;
use App\Policies\ClientPolicy;
use App\Policies\ContentCalendarEntryPolicy;
use App\Policies\ContentPillarPolicy;
use App\Policies\TaskPolicy;
use App\Policies\UpworkPolicy;
use App\Policies\UserPolicy;
use App\Policies\WorkspacePolicy;
use App\Services\Content\ContentTypeService;
use App\Services\Database\PendingMigrations;
use App\Services\Queue\QueueHealth;
use App\Services\Realtime\RealtimeSignals;
use App\Services\Security\RowLevelSecurity;
use App\Services\Upwork\Client\FakeUpworkClient;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\Client\UpworkClient;
use App\Services\Upwork\Enrichers\ProposalEnricher;
use App\Services\Upwork\UpworkDriver;
use App\Services\Upwork\UpworkProposalService;
use App\Services\Upwork\UpworkSchema;
use App\Support\OfflineMode;
use App\Support\StagingSafety;
use App\Support\Tenancy\DatabaseContext;
use App\Support\Tenancy\TenantContext;
use App\View\Composers\PortalComposer;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\PostgresConnection;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(ContentTypeService::class);
        $this->app->scoped(TenantContext::class, fn () => new TenantContext);
        $this->app->singleton(DatabaseContext::class);
        $this->app->singleton(QueueHealth::class);
        $this->app->singleton(RealtimeSignals::class);
        Connection::resolverFor('pgsql', fn ($pdo, $database, $prefix, $config) => config('database.rls') && ($config['name'] ?? null) !== 'pgsql_owner'
            ? new ContextualPostgresConnection($pdo, $database, $prefix, $config)
            : new PostgresConnection($pdo, $database, $prefix, $config));
        $this->app->scoped(PendingMigrations::class);
        $this->app->scoped(UpworkSchema::class);

        // The real API is used only when explicitly configured; fixtures otherwise.
        // In production an unset UPWORK_DRIVER throws here instead of using fixtures.
        $this->app->bind(UpworkClient::class, fn ($app) => UpworkDriver::current() === UpworkDriver::GRAPHQL
            ? $app->make(GraphqlUpworkClient::class)
            : new FakeUpworkClient);

        // Proposal enrichers (none yet): tag classes with ProposalEnricher::TAG.
        $this->app->when(UpworkProposalService::class)->needs('$enrichers')->giveTagged(ProposalEnricher::TAG);
    }

    public function boot(): void
    {
        StagingSafety::apply($this->app);
        OfflineMode::apply();
        View::composer('welcome', PortalComposer::class);

        // Any migrate or rollback (Admin > Database or artisan) refreshes the pending count.
        Event::listen(MigrationsEnded::class, fn () => $this->app->make(PendingMigrations::class)->forget());
        // A new table is closed to the portal until its policies exist, so renew them straight away.
        Event::listen(MigrationsEnded::class, function (): void {
            if (config('database.rls')) {
                // The portal's own role cannot create policies.
                $connection = DB::connection(filled(config('database.connections.pgsql_owner.username')) ? 'pgsql_owner' : null);
                $schema = $connection->selectOne('select current_schema() as name')->name;
                $connection->transaction(fn () => array_map($connection->unprepared(...), RowLevelSecurity::install($schema, config('database.rls_role'))));
            }
        });
        $this->bindJobsToTheirWorkspace();
        $this->announceChanges();
        Event::listen(Looping::class, fn () => $this->app->make(QueueHealth::class)->workerSeen());
        Event::listen(JobFailed::class, fn (JobFailed $event) => $this->app->make(QueueHealth::class)->reportFailure($event));

        Gate::policy(Workspace::class, WorkspacePolicy::class);
        Gate::policy(Client::class, ClientPolicy::class);
        Gate::policy(ClientDocument::class, ClientDocumentPolicy::class);
        Gate::policy(ClientCompetitor::class, ClientCompetitorPolicy::class);
        Gate::policy(ClientAiConfig::class, ClientAiConfigPolicy::class);
        Gate::policy(ClientIntegration::class, ClientIntegrationPolicy::class);
        Gate::policy(ContentPillar::class, ContentPillarPolicy::class);
        Gate::policy(ContentCalendarEntry::class, ContentCalendarEntryPolicy::class);
        Gate::policy(Article::class, ArticlePolicy::class);
        Gate::policy(Task::class, TaskPolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        // Upwork automation and platform settings are Super Admin only.
        Gate::define('manage-upwork', [UpworkPolicy::class, 'manage']);
        Gate::define('manage-platform-settings', [UpworkPolicy::class, 'manageSettings']);
        // Admin › Database: running migrations, rollbacks and seeders.
        Gate::define('manage-roles', fn (User $user): bool => $user->is_active && $user->isSuperAdmin());
        Gate::define('manage-database', fn (User $user): bool => $user->isSuperAdmin() && $user->is_active);
    }

    /** Live updates: collect changes while working, send one signal when the work is done. */
    private function announceChanges(): void
    {
        $signals = $this->app->make(RealtimeSignals::class);
        foreach (RealtimeSignals::watched() as $model) {
            $model::saved($signals->modelChanged(...));
            $model::deleted($signals->modelChanged(...));
        }
        $this->app->terminating($signals->flush(...));
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn () => $signals->flush());
    }

    /**
     * A job carries the workspace it belongs to, and its database access is
     * limited to it. A job that names neither a workspace nor the platform
     * reaches no protected rows.
     */
    private function bindJobsToTheirWorkspace(): void
    {
        Queue::createPayloadUsing(function ($connection, $queue, array $payload): array {
            $job = $payload['data']['command'] ?? null;

            return ['databaseContext' => match (true) {
                $job instanceof RunsInWorkspace => ['workspace', null, $job->workspaceId()],
                $job instanceof RunsOnPlatform => ['platform', null, null],
                default => ['', null, null],
            }];
        });
        $context = $this->app->make(DatabaseContext::class);
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $context->enter($event->job->payload()['databaseContext'] ?? ['', null, null]));
        // The exception event comes after failed(), so failed() still sees its workspace.
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn () => $context->leave());
    }
}
