<?php

namespace App\Services\Authorization;

/**
 * Permissions added for Portal 2027. Each entry lists the roles that get the
 * grant by default; OPTIONAL lists roles that may be given it by a Super Admin
 * but do not receive it automatically (payment approval, for example).
 *
 * The cutover migration has its own frozen copy of these grants, so changing
 * this list never changes an existing installation without a new migration.
 */
final class Portal2027Grants
{
    private const A = ['admin'];

    private const AS = ['admin', 'sales'];

    private const AT = ['admin', 'team_leader'];

    private const STAFF = ['admin', 'team_leader', 'writer', 'va'];

    private const TEAM = ['admin', 'sales', 'team_leader', 'writer', 'va'];

    private const CLIENT = ['client'];

    /** Eligible, never granted by default. */
    public const OPTIONAL = [
        'money.payments.approve' => ['admin'],
        'people.training.manage' => ['team_leader'],
        'sales.leads.view' => ['team_leader'],
    ];

    /** @return array<string, array{subject: string, actions: array<string, list<string>>, description: string, parent: ?string}> */
    public static function groups(): array
    {
        $client = 'workspace.clients.view';

        return [
            'sales.leads' => self::group('leads', ['view' => self::AS, 'create' => self::AS, 'update' => self::AS, 'delete' => self::A, 'import' => self::AS, 'convert' => self::AS], 'Lead database and messages. Converting creates a client without commercial terms.'),
            'sales.types' => self::group('sales types', ['view' => self::AS, 'manage' => self::A], 'Sources used to filter leads and clients.'),
            'sales.proposals' => self::group('proposal pages', ['view' => self::AS, 'create' => self::AS, 'update' => self::AS], 'Private proposal pages for leads. Upwork proposals are not included.', 'sales.leads.view'),
            'sales.schedule' => self::group('send schedule', ['view' => self::AS, 'update' => self::AS], 'Daily limit, weekend switch and scheduled outreach.', 'sales.leads.view'),
            'sales.finder' => self::group('lead finder', ['view' => self::AS, 'run' => self::AS], 'Finds businesses for a niche and area.', 'sales.leads.view'),
            'inbox.messages' => self::group('inbox messages', ['view' => ['admin', 'sales', 'team_leader'], 'create' => ['admin', 'sales', 'team_leader'], 'reply' => ['admin', 'sales', 'team_leader'], 'reassign' => ['admin', 'sales', 'team_leader']], 'Admins see every message. Team Leaders and Sales see only messages assigned to them.'),
            'inbox.outbox' => self::group('client emails', ['view' => self::AT, 'create' => self::AT, 'approve' => ['team_leader']], 'Emails to clients. Only the Team Leader responsible for the client can approve one.'),
            'commercial.terms' => self::group('commercial terms', ['view' => self::A, 'update' => self::A], 'Prices, retainers and agency margin.', $client),
            'commercial.offers' => self::group('writer offers', ['view' => self::AT], 'The rate a Team Leader may offer. Client price and margin stay hidden.', $client),
            'commercial.access' => self::group('access details', ['view' => self::AT, 'reveal' => self::A, 'update' => self::A], 'Status of client logins. Revealing a login is a separate, logged action.', $client),
            'delivery.workflow' => self::group('delivery workflow', ['view' => self::STAFF, 'manage' => self::AT], 'Briefs, assignment and stage changes. Contributors move only their own work.', 'delivery.articles.view'),
            'delivery.comments' => self::group('editor comments', ['view' => self::STAFF, 'create' => self::STAFF], 'Internal comments on a piece.', 'delivery.articles.view'),
            'delivery.uploads' => self::group('upload queue', ['view' => ['admin', 'team_leader', 'va'], 'record' => ['admin', 'team_leader', 'va']], 'Client-approved pieces waiting to go live, and their live URLs.', 'delivery.articles.view'),
            'delivery.action_plans' => self::group('action plans', ['view' => self::AT], 'Tasks and content by due date for accessible clients.', $client),
            'people.writers' => self::group('writers', ['view' => self::AT, 'update' => self::A], 'Writer profiles, scores and matching. Pay rates need commercial access.'),
            'people.profile' => self::group('own writer profile', ['view' => ['writer'], 'update' => ['writer']], 'Own preferences, onboarding and feedback.'),
            'people.training' => self::group('training', ['view' => self::TEAM, 'manage' => self::A], 'Training modules and quizzes.'),
            'people.policies' => self::group('policies', ['view' => self::TEAM, 'manage' => self::A], 'Policies and procedures, with read confirmations.'),
            'people.updates' => self::group('updates', ['view' => self::TEAM, 'manage' => self::AT], 'Industry updates from accepted sources.'),
            'money.invoices' => self::group('client invoices', ['view' => self::A, 'create' => self::A, 'update' => self::A, 'remind' => self::A], 'Client invoices, GST, exchange rates and reminder drafts.'),
            'money.writer_invoices' => self::group('writer invoices', ['view' => self::A, 'review' => self::A], 'Calculated and uploaded writer invoices.'),
            'money.payments' => self::group('payments', ['view' => self::A, 'approve' => []], 'Approving payments is off for Admins unless a Super Admin enables it.'),
            'money.revenue' => self::group('revenue', ['view' => self::A], 'Agency revenue in AUD.'),
            'money.own_pay' => self::group('own pay', ['view' => ['writer'], 'submit' => ['writer']], 'Own calculated pay and invoice upload.'),
            'reporting.agency' => self::group('agency performance', ['view' => self::A], 'Output, sales, income and writer comparison.'),
            'reporting.performance' => self::group('client performance', ['view' => self::AT, 'update' => self::AT], 'Tracked keywords and performance figures for accessible clients.', $client),
            'reporting.satisfaction' => self::group('satisfaction scores', ['view' => self::AT, 'update' => self::A], 'Client satisfaction and its inputs.', $client),
            'reporting.surveys' => self::group('surveys and reviews', ['view' => self::AT, 'send' => self::AT], 'Survey answers and reviews for accessible clients.', $client),
            'reporting.ai_costs' => self::group('AI costs', ['view' => self::A], 'AI usage and cost per client.'),
            'portal.overview' => self::group('client dashboard', ['view' => self::CLIENT], 'The client portal home page.', 'workspace.directory.view'),
            'portal.content' => self::group('content plan', ['view' => self::CLIENT, 'approve' => self::CLIENT], 'Own content plan. Approve pieces or request changes.', 'portal.overview.view'),
            'portal.keywords' => self::group('own keywords', ['update' => self::CLIENT], 'Choosing which keywords to follow on the dashboard.', 'portal.overview.view'),
            'portal.action_plan' => self::group('client action plan', ['view' => self::CLIENT], 'Own client-visible work.', 'portal.overview.view'),
            'portal.requests' => self::group('requests', ['view' => self::CLIENT, 'create' => self::CLIENT], 'Requests sent to the account lead.', 'portal.overview.view'),
            'portal.ask' => self::group('Ask Bough', ['view' => self::CLIENT], 'Questions answered from own account data only.', 'portal.overview.view'),
            'portal.surveys' => self::group('client surveys', ['view' => self::CLIENT, 'respond' => self::CLIENT], 'Own surveys.', 'portal.overview.view'),
            'portal.documents' => self::group('own documents', ['upload' => self::CLIENT], 'Sending files, for clients whose record allows it.', 'portal.overview.view'),
            'portal.reports' => self::group('client reports', ['view' => self::CLIENT], 'Reports marked visible to the client.', 'portal.overview.view'),
        ];
    }

    /** @return array<string, list<string>> role => default permission keys */
    public static function defaults(): array
    {
        $byRole = [];
        foreach (self::groups() as $prefix => $group) {
            foreach ($group['actions'] as $action => $roles) {
                foreach ($roles as $role) {
                    $byRole[$role][] = "$prefix.$action";
                }
            }
        }

        return $byRole;
    }

    private static function group(string $subject, array $actions, string $description, ?string $parent = null): array
    {
        return compact('subject', 'actions', 'description', 'parent');
    }
}
