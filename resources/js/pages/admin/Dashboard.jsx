import React from 'react';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import StatsGrid from '@/components/ui/StatsGrid';
import Table from '@/components/ui/Table';
import WorkspaceAvatar from '@/components/ui/WorkspaceAvatar';
import PageHeader from '@/components/layout/PageHeader';
import PendingMigrationsBanner from '@/pages/admin/database/components/PendingMigrationsBanner';
import { platformStats } from '@/pages/admin/components/platformStats';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import { labelize } from '@/utils/text';

export default function AdminDashboard({ title }) {
    const { pageData } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const workspaces = pageData.workspaces || [];

    return (
        <div className="page-stack">
            <PageHeader eyebrow="Platform overview" title={title} description="Monitor workspace health, users, client volume, and platform operations." />
            <PendingMigrationsBanner count={pageData.pending_migrations} />
            <StatsGrid stats={platformStats(pageData.stats || [])} />
            <div className="grid-two">
                <Card title="Recent Activity">
                    <div className="list">
                        {(pageData.recent_activity || []).map((activity, index) => (
                            <div className="list-row" key={`${activity.action}-${index}`}>
                                <strong>{labelize(activity.action.replace('.', ' '))}</strong>
                                <span className="muted">{activity.workspace} · {activity.source} · {formatDateTime(activity.created_at, 'recently')}</span>
                            </div>
                        ))}
                        {!(pageData.recent_activity || []).length ? <div className="card-pad muted">No activity has been recorded yet.</div> : null}
                    </div>
                </Card>
                <Card title="Operational Warnings" padded>
                    <div className="list">
                        {(pageData.integration_warnings || []).map((integration, index) => (
                            <div className="list-row" key={`${integration.provider}-${index}`}>
                                <strong>{labelize(integration.provider)} · {labelize(integration.status)}</strong>
                                <span className="muted">{integration.workspace} · {integration.client} · {formatDateTime(integration.updated_at, 'recently')}</span>
                            </div>
                        ))}
                        {!(pageData.integration_warnings || []).length ? <p className="muted text-sm">No integration warnings. Connected services have not reported a problem.</p> : null}
                    </div>
                </Card>
            </div>
            <Card title="Workspaces" action={<Badge status="active">{workspaces.filter((workspace) => workspace.is_active).length} active</Badge>}>
                <Table
                    columns={[
                        { key: 'name', label: 'Name', render: (workspace) => <span className="flex min-w-0 items-center gap-3"><WorkspaceAvatar id={workspace.id} name={workspace.name} logoUrl={workspace.logo_url} size={28} /><span className="strong-link min-w-0 break-words">{workspace.name}</span></span> },
                        { key: 'users_count', label: 'Users' },
                        { key: 'clients_count', label: 'Clients' },
                        { key: 'without_leader_count', label: 'No Team Leader', render: (workspace) => (workspace.without_leader_count ? <a className="strong-link" href={`/${workspace.slug}/clients?team_leader=missing`}>{workspace.without_leader_count}</a> : 0) },
                        { key: 'documents_count', label: 'Documents' },
                        { key: 'tasks_count', label: 'Tasks' },
                        { key: 'storage', label: 'Storage' },
                        { key: 'is_active', label: 'Status', render: (workspace) => <Badge status={workspace.is_active ? 'active' : 'on_hold'}>{workspace.is_active ? 'active' : 'inactive'}</Badge> },
                    ]}
                    rows={workspaces}
                    rowKey={(workspace) => workspace.slug}
                />
            </Card>
        </div>
    );
}
