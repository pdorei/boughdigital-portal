<?php

namespace App\Providers;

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
use App\Services\Database\PendingMigrations;
use App\Services\Upwork\Client\FakeUpworkClient;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\Client\UpworkClient;
use App\Services\Upwork\Enrichers\ProposalEnricher;
use App\Services\Upwork\UpworkDriver;
use App\Services\Upwork\UpworkProposalService;
use App\Services\Upwork\UpworkSchema;
use App\Support\Tenancy\TenantContext;
use App\View\Composers\PortalComposer;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class, fn () => new TenantContext);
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
        View::composer('welcome', PortalComposer::class);

        // Any migrate or rollback (Admin > Database or artisan) refreshes the pending count.
        Event::listen(MigrationsEnded::class, fn () => $this->app->make(PendingMigrations::class)->forget());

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
}
