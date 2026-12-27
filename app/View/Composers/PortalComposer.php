<?php

namespace App\View\Composers;

use App\Enums\ArticleScoreCategory;
use App\Enums\ArticleScoreType;
use App\Enums\ArticleStage;
use App\Enums\ArticleStatus;
use App\Enums\ClientStatus;
use App\Enums\CompetitorTier;
use App\Enums\CompetitorType;
use App\Enums\ContentCalendarStatus;
use App\Enums\ContentType;
use App\Enums\DocumentFolder;
use App\Enums\DocumentSource;
use App\Enums\FunnelStage;
use App\Enums\InboxCategory;
use App\Enums\IntegrationAuthType;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationStatus;
use App\Enums\MessageChannel;
use App\Enums\SearchIntent;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkJobType;
use App\Enums\UpworkProposalStatus;
use App\Enums\UpworkRunStatus;
use App\Enums\UpworkSampleFormat;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterProfile;
use App\Services\Auth\GoogleSignInService;
use App\Services\Auth\TwoFactorService;
use App\Services\Authorization\WorkspacePermissions;
use App\Services\Content\CalendarExportService;
use App\Services\Content\ContentTypeService;
use App\Services\DateTime\DateTimePreferenceService;
use App\Services\Portal\ClientPortalService;
use App\Services\Realtime\RealtimeSignals;
use App\Services\Users\StaffDetailsService;
use App\Support\Tenancy\TenantContext;
use App\Support\WriterTopics;
use Illuminate\Support\Arr;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View;

/**
 * Builds window.__BOUGH_APP__, the bootstrap payload for the React shell.
 */
class PortalComposer
{
    public function __construct(private DateTimePreferenceService $dates, private TwoFactorService $twoFactor) {}

    public function compose(View $view): void
    {
        $data = $view->getData();
        $user = request()->user();
        $workspace = $data['workspace'] ?? null;
        if ($user && $workspace && (request()->attributes->get('client_portal') || ($data['page'] ?? null) === 'client-home')) {
            $view->with('boughPayload', [
                'page' => $data['page'],
                'section' => 'portal',
                'user' => $this->user($user, $workspace),
                'workspace' => $this->workspace($workspace),
                'abilities' => array_filter(WorkspacePermissions::abilities($user, $workspace)),
                'datePreferences' => $this->dates->resolveWithSources($user, $workspace),
                'csrf' => csrf_token(),
                'realtime' => $this->realtime(),
                'portalClient' => $this->portalClient($user, $workspace),
                'pageData' => [],
            ]);

            return;
        }
        if ($user && $workspace && request()->attributes->get('client_directory')) {
            $view->with('boughPayload', [
                'page' => 'client-directory',
                'user' => $this->user($user, $workspace),
                'workspace' => $this->workspace($workspace),
                'abilities' => ['clients.directory' => $user->can('viewDirectory', [Client::class, $workspace])],
                'csrf' => csrf_token(),
                'realtime' => $this->realtime(),
                'pageData' => ['clients' => $data['pageData']['clients'] ?? []],
            ]);

            return;
        }
        if ($user && $workspace && request()->attributes->get('workspace_landing')) {
            $view->with('boughPayload', [
                'page' => 'workspace-landing',
                'user' => $this->user($user, $workspace),
                'workspace' => $this->workspace($workspace),
                'abilities' => WorkspacePermissions::abilities($user, $workspace),
                'csrf' => csrf_token(),
                'realtime' => $this->realtime(),
            ]);

            return;
        }
        $businessWorkspace = $workspace;

        /** @var ViewErrorBag $errors */
        $errors = view()->shared('errors', new ViewErrorBag);

        $view->with('boughPayload', [
            'page' => $data['page'] ?? 'welcome',
            'section' => $data['section'] ?? null,
            'user' => $user ? $this->user($user, $workspace) : null,
            'workspace' => $workspace ? $this->workspace($workspace) : null,
            'abilities' => $user ? $this->abilities($user, $workspace, $data['section'] ?? null) : [],
            'options' => $this->options(),
            'datePreferences' => $this->dates->resolveWithSources($user, $workspace),
            'datePreferenceOptions' => $this->dates->options($user, $workspace),
            'workspaceDatePreferences' => $this->dates->workspaceRawPreferences($businessWorkspace),
            'workspaceBusinessDatePreferences' => $this->dates->workspaceBusinessPreferences($businessWorkspace),
            'notificationCopies' => $user && ($data['section'] ?? null) !== 'portal' ? ['email' => (bool) ($user->notification_copies['email'] ?? false), 'slack' => (bool) ($user->notification_copies['slack'] ?? false)] : null,
            'userDatePreferences' => $this->dates->userRawPreferences($user),
            'csrf' => csrf_token(),
            'realtime' => $user ? $this->realtime() : null,
            'portalClient' => $user && $workspace ? $this->portalClient($user, $workspace) : null,
            'errors' => $errors->toArray(),
            'old' => session()->getOldInput(),
            'status' => session('status'),
            'googleSignIn' => ($data['page'] ?? null) === 'login' && GoogleSignInService::isConfigured(),
            'resetToken' => $data['resetToken'] ?? null,
            'resetEmail' => $data['resetEmail'] ?? null,
            'invited' => $data['invited'] ?? false,
            'pageData' => [...$data['pageData'] ?? [], ...$user && ($data['page'] ?? null) === 'profile' ? ['contact' => $this->contact($user, $workspace)] : []],
        ]);
    }

    /** The account a client's pages show until another one is chosen. */
    private function portalClient(User $user, Workspace $workspace): ?array
    {
        return $user->hasPermission('portal.overview.view', $workspace)
            // An email names the client it is about; only the account's own clients can be opened that way.
            ? ClientPortalService::clientsOf($workspace, $user)->reorder()->orderByRaw('clients.id = ? desc', [request()->integer('client')])->orderBy('clients.name')->first(['clients.id', 'clients.name'])?->only(['id', 'name'])
            : null;
    }

    /** Where the browser finds the realtime server. The key is public; the secret stays on the server. */
    private function realtime(): ?array
    {
        $settings = config('broadcasting.connections.reverb');

        return RealtimeSignals::enabled() && $settings['key'] ? [
            'key' => $settings['key'], 'host' => $settings['public']['host'], 'port' => $settings['public']['port'], 'secure' => $settings['public']['scheme'] === 'https',
        ] : null;
    }

    /** What someone may say about themselves. Location and Slack name belong to the workspace; clients have neither. */
    private function contact(User $user, ?Workspace $workspace): array
    {
        $staff = $workspace && ($role = $user->membershipFor($workspace)?->role) && $role !== UserRole::Client;

        return ['phone' => $user->phone, 'details' => $staff ? ($user->staffProfiles()->where('workspace_id', $workspace->id)->first() ?? new WriterProfile)->only(StaffDetailsService::OWN) : null];
    }

    private function user(User $user, ?Workspace $workspace): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->isSuperAdmin() ? 'super_admin' : ($workspace ? $user->roleInWorkspace($workspace)?->value : null),
            'avatar_url' => $user->avatar_url,
            'timezone' => $user->timezone,
            'date_format' => $user->date_format,
            'datetime_format' => $user->datetime_format,
            'two_factor_reminder' => $this->twoFactor->reminder($user),
            'workspace' => $workspace ? $this->workspace($workspace) : null,
            'memberships' => $user->isSuperAdmin() ? [] : $user->activeWorkspaces()->orderBy('name')->get()->map(fn ($w) => [...$this->workspace($w), 'role' => UserRole::from($w->pivot->role)->label()]),
        ];
    }

    private function workspace(Workspace $workspace): array
    {
        return [
            'id' => $workspace->id,
            'name' => $workspace->name,
            'slug' => $workspace->slug,
            'logo_url' => $workspace->logo_url,
            'primary_colour' => $workspace->primary_colour,
            'accent_colour' => $workspace->accent_colour,
        ];
    }

    /**
     * Page-level abilities for showing or hiding controls. The server still
     * authorizes every request; these flags only shape the UI.
     */
    private function abilities(User $user, ?Workspace $workspace, ?string $section): array
    {
        if ($section === 'admin') {
            return [
                '*' => $user->isSuperAdmin(),
                'upwork.manage' => $user->can('manage-upwork'),
                'settings.manage' => $user->can('manage-platform-settings'),
                'roles.manage' => $user->can('manage-roles'),
                'database.manage' => $user->can('manage-database'),
            ];
        }

        if (! $workspace) {
            return [];
        }

        return [
            ...WorkspacePermissions::abilities($user, $workspace),
            'clients.create' => $user->can('create', [Client::class, $workspace]),
            'tasks.create' => $user->can('create', [Task::class, $workspace]),
            'documents.create' => $user->hasPermission('operations.documents.upload', $workspace) || $user->hasPermission('operations.documents.link', $workspace),
            'team.manage' => $user->can('viewAny', [User::class, $workspace]),
            'settings.update' => $user->can('updateSettings', $workspace),
            'activity.view' => $user->can('viewActivity', $workspace),
        ];
    }

    private function options(): array
    {
        return [
            'client_statuses' => ClientStatus::options(),
            'task_statuses' => TaskStatus::options(),
            'task_priorities' => TaskPriority::options(),
            'document_folders' => DocumentFolder::options(),
            'document_sources' => DocumentSource::options(),
            'competitor_tiers' => CompetitorTier::options(),
            'competitor_types' => CompetitorType::options(),
            'integration_providers' => IntegrationProvider::options(),
            'integration_auth_types' => IntegrationAuthType::options(),
            'integration_statuses' => IntegrationStatus::options(),
            'content_calendar_statuses' => ContentCalendarStatus::options(),
            'content_types' => ($space = app(TenantContext::class)->maybeWorkspace()) ? array_values(array_map(fn (array $type) => Arr::only($type, ['value', 'label', 'is_active']), app(ContentTypeService::class)->all($space))) : ContentType::options(),
            'search_intents' => SearchIntent::options(), 'funnel_stages' => FunnelStage::options(), 'calendar_layouts' => CalendarExportService::layouts(),
            'industries' => WriterTopics::sectors(),
            'article_stages' => ArticleStage::options(),
            'inbox_categories' => InboxCategory::options(),
            'message_channels' => MessageChannel::options(),
            'article_statuses' => ArticleStatus::options(),
            'article_score_types' => ArticleScoreType::options(),
            'article_score_categories' => ArticleScoreCategory::options(),
            'upwork_job_statuses' => UpworkJobStatus::options(),
            'upwork_proposal_statuses' => UpworkProposalStatus::options(),
            'upwork_job_types' => UpworkJobType::options(),
            'upwork_run_statuses' => UpworkRunStatus::options(),
            'upwork_sample_formats' => UpworkSampleFormat::options(),
            'roles' => UserRole::options(),
            'workspace_roles' => UserRole::options(workspaceOnly: true),
            'role_filters' => UserRole::options(includeLegacy: true),
            'workspace_role_filters' => UserRole::options(workspaceOnly: true, includeLegacy: true),
            'directory_role' => UserRole::Client->value,
            'all_client_roles' => array_map(fn (UserRole $role) => $role->value, UserRole::allClientRoles()),
            'pending_workspace_roles' => array_values(array_map(fn (UserRole $role) => $role->value,
                array_filter(UserRole::workspaceRoles(), fn (UserRole $role) => ! in_array($role, UserRole::portalRoles(), true)))),
        ];
    }
}
