import React from 'react';
import AdminActivity from '@/pages/admin/Activity';
import AdminClients from '@/pages/admin/Clients';
import AdminDashboard from '@/pages/admin/Dashboard';
import Roles from '@/pages/admin/roles/Index';
import AdminDatabase from '@/pages/admin/Database';
import AdminDocuments from '@/pages/admin/Documents';
import AdminIntegrations from '@/pages/admin/Integrations';
import AdminMcp from '@/pages/admin/Mcp';
import AdminConnections from '@/pages/admin/connections/Index';
import AdminSettings from '@/pages/admin/settings/Index';
import { inChosenWorkspace } from '@/pages/admin/components/ChosenWorkspace';
import AdminSystem from '@/pages/admin/System';
import UpworkAutomation from '@/pages/admin/upwork/Automation';
import UpworkCategories from '@/pages/admin/upwork/Categories';
import UpworkProfile from '@/pages/admin/upwork/Profile';
import UpworkJobs from '@/pages/admin/upwork/Jobs';
import UpworkOverview from '@/pages/admin/upwork/Overview';
import UpworkProposals from '@/pages/admin/upwork/Proposals';
import UpworkReview from '@/pages/admin/upwork/Review';
import AdminTasks from '@/pages/admin/Tasks';
import AdminUserCreate from '@/pages/admin/users/Create';
import AdminUserEdit from '@/pages/admin/users/Edit';
import AdminUsersIndex from '@/pages/admin/users/Index';
import UserShow from '@/pages/admin/users/Show';
import WorkspaceCreate from '@/pages/admin/workspaces/Create';
import WorkspaceEdit from '@/pages/admin/workspaces/Edit';
import WorkspaceIndex from '@/pages/admin/workspaces/Index';
import WorkspaceShow from '@/pages/admin/workspaces/Show';
import ActivityIndex from '@/pages/activity/Index';
import ForgotPassword from '@/pages/auth/ForgotPassword';
import WorkspaceSwitcher from '@/components/layout/WorkspaceSwitcher';
import Login from '@/pages/auth/Login';
import ResetPassword from '@/pages/auth/ResetPassword';
import ClientCreate from '@/pages/clients/Create';
import ClientEdit from '@/pages/clients/Edit';
import ClientDirectory from '@/pages/clients/Directory';
import ClientsIndex from '@/pages/clients/Index';
import ClientShow from '@/pages/clients/Show';
import ArticleCreate from '@/pages/content/articles/Create';
import ArticleEdit from '@/pages/content/articles/Edit';
import ArticleShow from '@/pages/content/articles/Show';
import Dashboard from '@/pages/dashboard/Dashboard';
import WorkspaceLanding from '@/pages/dashboard/WorkspaceLanding';
import DocumentsIndex from '@/pages/documents/Index';
import GenericPage from '@/pages/generic/GenericPage';
import Profile from '@/pages/profile/Profile';
import SettingsIndex from '@/pages/settings/Index';
import TasksIndex from '@/pages/tasks/Index';
import TeamCreate from '@/pages/team/Create';
import TeamEdit from '@/pages/team/Edit';
import TeamIndex from '@/pages/team/Index';
import TeamShow from '@/pages/team/Show';
import Operations from '@/pages/admin/operations/Index';
import MagicLink from '@/pages/auth/MagicLink';
import MagicLinkConfirm from '@/pages/auth/MagicLinkConfirm';
import TwoFactorChallenge from '@/pages/auth/TwoFactorChallenge';
import TwoFactorSettings from '@/pages/auth/TwoFactorSettings';
import Accounting from '@/pages/accounting/Index';
import ActionPlans from '@/pages/delivery/ActionPlans';
import Editor from '@/pages/delivery/editor/Index';
import MyWork from '@/pages/delivery/MyWork';
import Pieces from '@/pages/delivery/Pieces';
import Uploads from '@/pages/delivery/Uploads';
import InboxPage from '@/pages/inbox/Index';
import MyPay from '@/pages/people/MyPay';
import Training from '@/pages/people/training/Index';
import Updates from '@/pages/people/Updates';
import LinkProspects from '@/pages/links/Index';
import Writers from '@/pages/people/writers/Index';
import ClientActionPlan from '@/pages/portal/ActionPlan';
import Ask from '@/pages/portal/Ask';
import ContentPlan from '@/pages/portal/ContentPlan';
import ClientHome from '@/pages/portal/Home';
import ClientReports from '@/pages/portal/Reports';
import Requests from '@/pages/portal/Requests';
import Survey from '@/pages/portal/Survey';
import Calendar from '@/pages/delivery/Calendar';
import ContentTypesPage from '@/pages/delivery/ContentTypesPage';
import Performance from '@/pages/reporting/Performance';
import Reviews from '@/pages/reporting/Reviews';
import Sales from '@/pages/sales/Index';
import PortalLayout from '@/layouts/PortalLayout';
import AdminLayout from '@/layouts/AdminLayout';
import WorkspaceLayout from '@/layouts/WorkspaceLayout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { labelize } from '@/utils/text';

function AdminProfile() {
    return <Profile base="/admin" />;
}

const ADMIN_PAGES = {
    dashboard: AdminDashboard,
    sales: inChosenWorkspace(Sales),
    inbox: inChosenWorkspace(InboxPage),
    'action-plans': inChosenWorkspace(ActionPlans),
    accounting: inChosenWorkspace(Accounting),
    workspaces: WorkspaceIndex,
    'workspace-create': WorkspaceCreate,
    'workspace-show': WorkspaceShow,
    'workspace-edit': WorkspaceEdit,
    users: AdminUsersIndex,
    'user-create': AdminUserCreate,
    'user-show': UserShow,
    'user-edit': AdminUserEdit,
    clients: AdminClients,
    documents: AdminDocuments,
    tasks: AdminTasks,
    integrations: AdminIntegrations,
    mcp: AdminMcp,
    activity: AdminActivity,
    system: AdminSystem,
    roles: Roles,
    database: AdminDatabase,
    settings: AdminSettings,
    connections: AdminConnections,
    operations: Operations,
    'upwork-overview': UpworkOverview,
    'upwork-review': UpworkReview,
    'upwork-proposals': UpworkProposals,
    'upwork-jobs': UpworkJobs,
    'upwork-categories': UpworkCategories,
    'upwork-profile': UpworkProfile,
    'upwork-automation': UpworkAutomation,
    profile: AdminProfile,
};

const WORKSPACE_PAGES = {
    dashboard: Dashboard,
    clients: ClientsIndex,
    'client-detail': ClientShow,
    'client-create': ClientCreate,
    'client-edit': ClientEdit,
    'article-create': ArticleCreate,
    'article-show': ArticleShow,
    'article-edit': ArticleEdit,
    tasks: TasksIndex,
    documents: DocumentsIndex,
    activity: ActivityIndex,
    settings: SettingsIndex,
    profile: Profile,
    sales: Sales,
    inbox: InboxPage,
    'action-plans': ActionPlans,
    calendar: Calendar,
    'content-types': ContentTypesPage,
    'my-work': MyWork,
    pieces: Pieces,
    uploads: Uploads,
    editor: Editor,
    performance: Performance,
    reviews: Reviews,
    writers: Writers,
    training: Training,
    updates: Updates,
    links: LinkProspects,
    accounting: Accounting,
    'my-pay': MyPay,
};

// Pages of Client accounts. They use their own API and never a staff page.
const PORTAL_PAGES = {
    'client-home': ClientHome,
    'content-plan': ContentPlan,
    'action-plan': ClientActionPlan,
    requests: Requests,
    ask: Ask,
    survey: Survey,
    'client-reports': ClientReports,
};

const TEAM_PAGES = {
    team: TeamIndex,
    'team-create': TeamCreate,
    'team-show': TeamShow,
    'team-edit': TeamEdit,
};

function titleFor(page, section, pageData) {
    const titles = {
        'client-detail': pageData.client?.name,
        'client-create': 'Add client',
        'client-edit': `Edit ${pageData.client?.name}`,
        'article-create': 'New article',
        'article-show': pageData.article?.title,
        'article-edit': `Edit ${pageData.article?.title}`,
        'workspace-create': 'Create workspace',
        'workspace-show': pageData.workspace?.name,
        'workspace-edit': `Edit ${pageData.workspace?.name}`,
        'user-create': 'Create user',
        'user-show': pageData.selected_user?.name,
        'user-edit': `Edit ${pageData.selected_user?.name}`,
        'team-create': 'Add team member',
        'team-show': pageData.selected_user?.name,
        'team-edit': `Edit ${pageData.selected_user?.name}`,
        'action-plans': 'Action plans',
        'my-work': 'My work',
        mcp: 'MCP',
        calendar: 'Editorial calendar',
        'content-types': 'Content types',
        uploads: 'Upload queue',
        reviews: 'Surveys and reviews',
        training: 'Training and policies',
        'my-pay': 'My pay',
        'client-home': 'Dashboard',
        'content-plan': 'Content plan',
        'action-plan': 'Action plan',
        ask: 'Ask Bough',
        'client-reports': 'Reports',
        operations: 'Prompts and services',
        'upwork-overview': 'Upwork overview',
        'upwork-review': 'Upwork review',
        'upwork-proposals': 'Upwork proposals',
        'upwork-jobs': 'Upwork jobs',
        'upwork-categories': 'Upwork categories',
        'upwork-profile': 'Upwork profile',
        'upwork-automation': 'Upwork search settings',
    };

    if (section === 'admin' && page === 'dashboard') return 'Platform dashboard';

    return titles[page] || labelize(page || 'dashboard');
}

export default function Router() {
    const { page, pageData, section, workspaceSlug } = useWorkspace();

    if (page === 'client-directory') return <ClientDirectory />;
    if (page === 'workspace-landing') return <WorkspaceLanding />;
    if (page === 'choose-workspace') return <WorkspaceSwitcher chooser />;
    if (page === 'login') return <Login />;
    if (page === 'forgot-password') return <ForgotPassword />;
    if (page === 'reset-password') return <ResetPassword />;
    if (page === 'magic-link') return <MagicLink />;
    if (page === 'magic-link-confirm') return <MagicLinkConfirm />;
    if (page === 'two-factor-challenge') return <TwoFactorChallenge />;
    if (page === 'two-factor-settings') return <TwoFactorSettings />;

    const title = titleFor(page, section, pageData);

    if (section === 'admin') {
        const Page = ADMIN_PAGES[page] || GenericPage;

        return (
            <AdminLayout title={title}>
                <Page title={title} />
            </AdminLayout>
        );
    }

    const base = `/${workspaceSlug}`;

    if (section === 'portal') {
        const Page = PORTAL_PAGES[page] || GenericPage;

        return (
            <PortalLayout title={title}>
                <Page title={title} base={base} />
            </PortalLayout>
        );
    }

    const TeamPage = TEAM_PAGES[page];
    const Page = WORKSPACE_PAGES[page] || GenericPage;

    return (
        <WorkspaceLayout title={title}>
            {TeamPage ? <TeamPage base={`${base}/team`} /> : <Page title={title} base={base} />}
        </WorkspaceLayout>
    );
}
