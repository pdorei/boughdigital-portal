import {
    Activity,
    BarChart3,
    BriefcaseBusiness,
    CalendarCheck,
    CalendarDays,
    CheckCircle2,
    CircleHelp,
    ClipboardCheck,
    ClipboardList,
    Database,
    DatabaseZap,
    FileText,
    GraduationCap,
    Handshake,
    Inbox,
    LayoutDashboard,
    PlugZap,
    Link2,
    ListChecks,
    MessageSquare,
    Newspaper,
    PenLine,
    Radar,
    ReceiptText,
    Send,
    Settings,
    Settings2,
    Tags,
    SlidersHorizontal,
    Shapes,
    ShieldCheck,
    Sparkles,
    Star,
    Upload,
    UserRound,
    Users,
} from 'lucide-react';

// `ability` hides links the user cannot open (a list means any of them); the
// routes are authorized server-side. `personal` pages show the signed-in
// member's own records, so platform accounts, which have none, do not list them.
// `tab` opens one section of a page; `first` marks the section shown without one.
// `home` is the menu section of the page. The menu follows the order of this
// list, so keep the pages of one section together.
const PAGES = {
    dashboard: { slug: 'dashboard', label: 'Overview', icon: LayoutDashboard },
    myWork: { home: 'My work', slug: 'my-work', tab: 'assignments', first: true, ability: 'people.profile.view', personal: true, label: 'My work', icon: PenLine, badge: 'my-work' },
    myFeedback: { home: 'My work', slug: 'my-work', tab: 'feedback', ability: 'people.profile.view', personal: true, label: 'My feedback', icon: MessageSquare },
    myPay: { home: 'My work', slug: 'my-pay', ability: 'money.own_pay.view', personal: true, label: 'My pay', icon: ReceiptText },
    salesOverview: { home: 'Sales', slug: 'sales', tab: 'overview', first: true, ability: 'sales.leads.view', label: 'Sales overview', icon: BarChart3 },
    leads: { home: 'Sales', slug: 'sales', tab: 'leads', ability: 'sales.leads.view', label: 'Lead database', icon: Handshake },
    queue: { home: 'Sales', slug: 'sales', tab: 'proposals', ability: 'sales.proposals.view', label: 'Proposal queue', icon: Send },
    finder: { home: 'Sales', slug: 'sales', tab: 'lead-finder', ability: 'sales.finder.view', label: 'Find new leads', icon: Radar },
    inbox: { home: 'Operations', slug: 'inbox', ability: ['inbox.messages.view', 'inbox.outbox.view'], label: 'Inbox', icon: Inbox, badge: 'inbox' },
    actionPlans: { home: 'Operations', slug: 'action-plans', ability: 'delivery.action_plans.view', label: 'Action plans', icon: CalendarCheck },
    tasks: { home: 'Operations', slug: 'tasks', ability: 'operations.tasks.view', label: 'Tasks', icon: CheckCircle2 },
    clients: { home: 'Delivery', slug: 'clients', ability: 'workspace.clients.view', label: 'Clients', icon: BriefcaseBusiness, active: ['clients', 'client-detail', 'client-create', 'client-edit'] },
    calendar: { home: 'Delivery', slug: 'calendar', ability: 'delivery.calendar.update', label: 'Editorial calendar', icon: CalendarDays },
    editor: { home: 'Delivery', slug: 'pieces', ability: 'delivery.articles.view', label: 'Article editor', icon: FileText, active: ['pieces', 'editor'] },
    documents: { home: 'Delivery', slug: 'documents', ability: 'operations.documents.view', label: 'Documents', icon: ClipboardList },
    contentTypes: { home: 'Delivery', slug: 'content-types', ability: 'delivery.workflow.manage', label: 'Content types', icon: Shapes },
    links: { home: 'Delivery', slug: 'links', ability: 'operations.competitors.view', label: 'Link prospects', icon: Link2 },
    uploads: { home: 'Delivery', slug: 'uploads', ability: 'delivery.uploads.view', label: 'Upload queue', icon: Upload, badge: 'uploads' },
    performance: { home: 'Performance', slug: 'performance', ability: 'reporting.performance.view', label: 'Performance', icon: BarChart3 },
    accounting: { home: 'Performance', slug: 'accounting', ability: ['money.invoices.view', 'money.writer_invoices.view'], label: 'Accounting', icon: ReceiptText },
    reviews: { home: 'Performance', slug: 'reviews', ability: 'reporting.surveys.view', label: 'Reviews and surveys', icon: Star },
    writers: { home: 'Team', slug: 'writers', ability: 'people.writers.view', label: 'Writers', icon: UserRound },
    team: { home: 'Team', slug: 'team', label: 'Team', icon: Users, ability: 'team.manage', active: ['team', 'team-create', 'team-show', 'team-edit'] },
    onboarding: { home: 'Team', slug: 'my-work', tab: 'onboarding', ability: 'people.profile.view', personal: true, label: 'Onboarding', icon: ClipboardCheck },
    training: { home: 'Team', slug: 'training', ability: ['people.training.view', 'people.policies.view'], label: 'Training', icon: GraduationCap },
    updates: { home: 'Team', slug: 'updates', ability: 'people.updates.view', label: 'Updates', icon: Newspaper },
    settings: { home: 'Settings', slug: 'settings', ability: 'workspace.settings.view', label: 'Settings', icon: Settings },
    activity: { home: 'Settings', slug: 'activity', label: 'Activity', icon: Activity, ability: 'activity.view' },
};

// Pages a role finds in another section or order than their home. The other pages of that section follow them.
const ROLE_SECTIONS = {
    writer: { 'My work': ['myWork', 'editor', 'myFeedback', 'myPay'] },
    va: { Delivery: ['uploads', 'tasks', 'documents'] },
};

// These roles land on an item of their own menu, so the overview is not listed.
const WITHOUT_OVERVIEW = ['sales', 'writer', 'va'];

/** The workspace menu of a role: every page once, under its section. The sidebar hides what the user cannot open, and empty sections. */
export function workspaceNav(role) {
    const own = ROLE_SECTIONS[role] || {};
    const placed = Object.values(own).flat();
    const keys = Object.keys(PAGES).filter((key) => key !== 'dashboard');
    const sections = [...new Set(keys.map((key) => PAGES[key].home))];
    const overview = role === 'team_leader' ? { ...PAGES.dashboard, label: 'My team' } : PAGES.dashboard;

    return [
        ...(WITHOUT_OVERVIEW.includes(role) ? [] : [overview]),
        ...sections.flatMap((section) => [
            { type: 'section', label: section },
            ...(own[section] || []).map((key) => PAGES[key]),
            ...keys.filter((key) => PAGES[key].home === section && !placed.includes(key)).map((key) => PAGES[key]),
        ]),
    ];
}

/** The client portal. Staff pages are never listed here. */
export const PORTAL_NAV_ITEMS = [
    { slug: 'dashboard', label: 'Dashboard', icon: LayoutDashboard, active: ['client-home'] },
    { type: 'section', label: 'Content' },
    { slug: 'content-plan', ability: 'portal.content.view', label: 'Content plan', icon: FileText },
    { slug: 'action-plan', ability: 'portal.action_plan.view', label: 'Action plan', icon: CalendarCheck },
    { type: 'section', label: 'Support' },
    { slug: 'requests', ability: 'portal.requests.view', label: 'Requests', icon: MessageSquare },
    { slug: 'ask', ability: 'portal.ask.view', label: 'Ask Bough', icon: CircleHelp },
    { type: 'section', label: 'Results' },
    { slug: 'client-reports', ability: 'portal.reports.view', label: 'Reports', icon: BarChart3 },
    { slug: 'survey', ability: 'portal.surveys.view', label: 'Survey', icon: Star },
];

export const ADMIN_NAV_ITEMS = [
    { slug: 'dashboard', label: 'Dashboard', icon: LayoutDashboard },
    { type: 'section', label: 'Sales' },
    PAGES.salesOverview,
    PAGES.leads,
    PAGES.queue,
    PAGES.finder,
    { type: 'section', label: 'Operations' },
    PAGES.inbox,
    PAGES.actionPlans,
    { type: 'section', label: 'Money' },
    { ...PAGES.accounting, exceptTabs: ['invoices', 'writers'] },
    { slug: 'accounting', tab: 'invoices', ability: 'money.invoices.view', label: 'Client invoices', icon: FileText },
    { slug: 'accounting', tab: 'writers', ability: 'money.writer_invoices.view', label: 'Writer invoices', icon: PenLine },
    { type: 'section', label: 'Platform' },
    { slug: 'workspaces', label: 'Workspaces', icon: BriefcaseBusiness, active: ['workspaces', 'workspace-create', 'workspace-show', 'workspace-edit'] },
    { slug: 'users', label: 'Users', icon: Users, active: ['users', 'user-create', 'user-show', 'user-edit'] },
    { slug: 'clients', label: 'Clients', icon: BriefcaseBusiness },
    { slug: 'documents', label: 'Documents', icon: ClipboardList },
    { slug: 'tasks', label: 'Tasks', icon: CheckCircle2 },
    { type: 'section', label: 'Services' },
    { slug: 'integrations', label: 'Integrations', icon: ShieldCheck },
    { slug: 'connections', label: 'Connections', icon: PlugZap, ability: 'settings.manage' },
    { slug: 'operations', label: 'Prompts and services', icon: Sparkles },
    { slug: 'mcp', label: 'MCP', icon: Database },
    { type: 'section', label: 'Upwork', ability: 'upwork.manage' },
    { slug: 'upwork/overview', label: 'Overview', icon: Radar, ability: 'upwork.manage', active: ['upwork-overview'] },
    { slug: 'upwork/review', label: 'Review', icon: ClipboardCheck, ability: 'upwork.manage', active: ['upwork-review'], badge: 'upwork-review' },
    { slug: 'upwork/proposals', label: 'Proposals', icon: Send, ability: 'upwork.manage', active: ['upwork-proposals'], badge: 'upwork-proposals' },
    { slug: 'upwork/jobs', label: 'Jobs', icon: ListChecks, ability: 'upwork.manage', active: ['upwork-jobs'] },
    { slug: 'upwork/categories', label: 'Categories', icon: Tags, ability: 'upwork.manage', active: ['upwork-categories'] },
    { slug: 'upwork/profile', label: 'Profile', icon: UserRound, ability: 'upwork.manage', active: ['upwork-profile'] },
    { slug: 'upwork/automation', label: 'Search settings', icon: Settings2, ability: 'settings.manage', active: ['upwork-automation'] },
    { type: 'section', label: 'Monitoring' },
    { slug: 'activity', label: 'Activity', icon: Activity },
    { type: 'section', label: 'Configuration' },
    { slug: 'settings', label: 'Settings', icon: SlidersHorizontal, ability: 'settings.manage' },
    { slug: 'system', label: 'System', icon: Settings },
    { slug: 'roles', label: 'Roles & Permissions', icon: ShieldCheck, ability: 'roles.manage' },
    { slug: 'database', label: 'Database', icon: DatabaseZap, ability: 'database.manage' },
];
