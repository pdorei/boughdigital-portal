import React, { useState } from 'react';
import { ArrowRight, Briefcase, Files, ListChecks, UserCheck } from 'lucide-react';
import { getDashboard } from '@/api/workspaces';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import StatsGrid from '@/components/ui/StatsGrid';
import PageHeader from '@/components/layout/PageHeader';
import { usePermissions } from '@/hooks/usePermissions';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import ActivityFeed from '@/pages/activity/components/ActivityFeed';
import AgencyPerformance from '@/pages/dashboard/AgencyPerformance';
import TeamOverview from '@/pages/dashboard/TeamOverview';
import TaskManager from '@/pages/tasks/components/TaskManager';

const LIVE = { tasks: 'operations.tasks.view', delivery: 'delivery.articles.view', inbox: 'inbox.messages.view', outbox: 'inbox.outbox.view' };

export default function Dashboard({ base }) {
    const { can } = usePermissions();
    const { pageData, workspaceName, workspaceSlug } = useWorkspace();
    const [{ stats, waiting }, setData] = useState(pageData);
    useLive(['me', 'tasks', 'delivery', 'inbox', 'outbox'].filter((topic) => topic === 'me' || can(LIVE[topic])), () => getDashboard(workspaceSlug).then((response) => setData(response.data)).catch(() => {}));

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Dashboard" description="Your open work and the clients you can access." />
            <StatsGrid stats={[
                { permission: 'workspace.clients.view', label: 'Clients', value: stats.clients, trend: 'Visible to you', icon: Briefcase, variant: 'emerald' },
                { permission: 'operations.tasks.view', label: 'Open tasks', value: stats.open_tasks, trend: 'Across your clients', icon: ListChecks, variant: 'orange' },
                { permission: 'operations.tasks.view', label: 'Assigned to you', value: stats.my_open_tasks, trend: 'Open tasks', icon: UserCheck, variant: 'blue' },
                { permission: 'operations.documents.view', label: 'Documents', value: stats.documents, trend: 'Files and links', icon: Files, variant: 'violet' },
            ].filter((item) => can(item.permission))} />
            {waiting.length ? (
                <Card title="Waiting for you" padded>
                    <ul className="list">
                        {waiting.map((item) => (
                            <li className="list-row list-row-center" key={item.label}>
                                <span><strong>{item.label}</strong><span className="cell-sub">{item.count} waiting</span></span>
                                <Button href={`${base}/${item.path}`} icon={ArrowRight} variant="secondary" aria-label={`Open: ${item.label}`}>Open</Button>
                            </li>
                        ))}
                    </ul>
                </Card>
            ) : null}
            {can('delivery.workflow.manage') && can('people.writers.view') ? <TeamOverview base={base} /> : null}
            {can('reporting.agency.view') ? <AgencyPerformance /> : null}
            <div className="grid-two">
                {can('operations.tasks.view') && <Card title="My open tasks" padded>
                    <TaskManager base={base} fixedFilters={{ assigned_to: 'me', open: 1 }} perPage={5} emptyCopy="Nothing is assigned to you right now." />
                </Card>}
                {can('activity.view') ? (
                    <Card title="Recent activity">
                        <ActivityFeed base={base} perPage={6} paginate={false} />
                    </Card>
                ) : null}
            </div>
        </div>
    );
}
