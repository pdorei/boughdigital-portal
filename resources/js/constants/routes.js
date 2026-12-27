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
const PAGES = {
    dashboard: { slug: 'dashboard', label: 'Overview', icon: LayoutDashboard },
    salesOverview: { slug: 'sales', tab: 'overview', first: true, ability: 'sales.leads.view', label: 'Sales overview', icon: BarChart3 },
    leads: { slug: 'sales', tab: 'leads', ability: 'sales.leads.view', label: 'Lead database', icon: Handshake },
    queue: { slug: 'sales', tab: 'proposals', ability: 'sales.proposals.view', label: 'Proposal queue', icon: Send },
    finder: { slug: 'sales', tab: 'lead-finder', ability: 'sales.finder.view', label: 'Find new leads', icon: Radar },
    inbox: { slug: 'inbox', ability: ['inbox.messages.view', 'inbox.outbox.view'], label: 'Inbox', icon: Inbox, badge: 'inbox' },
    actionPlans: { slug: 'action-plans', ability: 'delivery.action_plans.view', label: 'Action plans', icon: CalendarCheck },
    clients: { slug: 'clients', ability: 'workspace.clients.view', label: 'Clients', icon: BriefcaseBusiness, active: ['clients', 'client-detail', 'client-create', 'client-edit'] },
    calendar: { slug: 'calendar', ability: 'delivery.calendar.update', label: 'Editorial calendar', icon: CalendarDays },
    editor: { slug: 'pieces', ability: 'delivery.articles.view', label: 'Article editor', icon: FileText, active: ['pieces', 'editor'] },
    documents: { slug: 'documents', ability: 'operations.documents.view', label: 'Documents', icon: ClipboardList },
    contentTypes: { slug: 'content-types', ability: 'delivery.workflow.manage', label: 'Content types', icon: Shapes },
    performance: { slug: 'performance', ability: 'reporting.performance.view', label: 'Performance', icon: BarChart3 },
    accounting: { slug: 'accounting', ability: ['money.invoices.view', 'money.writer_invoices.view'], label: 'Accounting', icon: ReceiptText },
    reviews: { slug: 'reviews', ability: 'reporting.surveys.view', label: 'Reviews and surveys', icon: Star },
    writers: { slug: 'writers', ability: 'people.writers.view', label: 'Writers', icon: UserRound },
    training: { slug: 'training', ability: ['people.training.view', 'people.policies.view'], label: 'Training', icon: GraduationCap },
    links: { slug: 'links', ability: 'operations.competitors.view', label: 'Link prospects', icon: Link2 },
    updates: { slug: 'updates', ability: 'people.updates.view', label: 'Updates', icon: Newspaper },
    settings: { slug: 'settings', ability: 'workspace.settings.view', label: 'Settings', icon: Settings },
    myWork: { slug: 'my-work', tab: 'assignments', first: true, ability: 'people.profile.view', personal: true, label: 'My work', icon: PenLine, badge: 'my-work' },
    myFeedback: { slug: 'my-work', tab: 'feedback', ability: 'people.profile.view', personal: true, label: 'My feedback', icon: MessageSquare },
    onboarding: { slug: 'my-work', tab: 'onboarding', ability: 'people.profile.view', personal: true, label: 'Onboarding', icon: ClipboardCheck },
    myPay: { slug: 'my-pay', ability: 'money.own_pay.view', personal: true, label: 'My pay', icon: ReceiptText },
    uploads: { slug: 'uploads', ability: 'delivery.uploads.view', label: 'Upload queue', icon: Upload, badge: 'uploads' },
    tasks: { slug: 'tasks', ability: 'operations.tasks.view', label: 'Tasks', icon: CheckCircle2 },
    team: { slug: 'team', label: 'Team', icon: Users, ability: 'team.manage', active: ['team', 'team-create', 'team-show', 'team-edit'] },
    activity: { slug: 'activity', label: 'Activity', icon: Activity, ability: 'activity.view' },
};

// The menu of each role, in the order of its work. A word in capitals starts a group.
const MENUS = {
    admin: ['dashboard', 'SALES', 'salesOverview', 'leads', 'queue', 'finder', 'OPERATIONS', 'inbox', 'actionPlans', 'DELIVERY', 'clients', 'calendar', 'editor', 'documents', 'contentTypes', 'PERFORMANCE', 'performance', 'accounting', 'reviews', 'TEAM', 'writers', 'training', 'updates', 'settings'],
    sales: ['salesOverview', 'leads', 'queue', 'finder', 'inbox', 'updates'],
    team_leader: ['dashboard', 'inbox', 'actionPlans', 'clients', 'calendar', 'editor', 'documents', 'contentTypes', 'performance', 'reviews', 'writers', 'training', 'updates'],
    writer: ['myWork', 'editor', 'myFeedback', 'onboarding', 'training', 'updates', 'myPay'],
    va: ['uploads', 'training', 'updates'],
};

// The home page of these roles is an item of their own menu.
const HOME = { sales: 'dashboard', writer: 'dashboard', va: 'dashboard' };

/** The menu of a role, then everything else its permissions open under "More". */
export function workspaceNav(role) {
    const menu = MENUS[role] || MENUS.admin;
    const rest = Object.keys(PAGES).filter((key) => !menu.includes(key) && key !== HOME[role]);
    const item = (key) => (key === 'dashboard' && role === 'team_leader' ? { ...PAGES[key], label: 'My team' } : PAGES[key]);

    return [
        ...menu.map((key) => (PAGES[key] ? item(key) : { type: 'section', label: key.charAt(0) + key.slice(1).toLowerCase() })),
        { type: 'section', label: 'More' },
        ...rest.map(item),
    ];
}

/** The client portal. Staff pages are never listed here. */
export const PORTAL_NAV_ITEMS = [
    { slug: 'dashboard', label: 'Dashboard', icon: LayoutDashboard, active: ['client-home'] },
    { slug: 'content-plan', ability: 'portal.content.view', label: 'Content plan', icon: FileText },
    { slug: 'action-plan', ability: 'portal.action_plan.view', label: 'Action plan', icon: CalendarCheck },
    { slug: 'requests', ability: 'portal.requests.view', label: 'Requests', icon: MessageSquare },
    { slug: 'ask', ability: 'portal.ask.view', label: 'Ask Bough', icon: CircleHelp },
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
