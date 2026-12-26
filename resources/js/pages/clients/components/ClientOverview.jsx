import { usePermissions } from '@/hooks/usePermissions';
import React from 'react';
import Card from '@/components/ui/Card';
import DetailList from '@/components/ui/DetailList';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import ActivityFeed from '@/pages/activity/components/ActivityFeed';
import TaskManager from '@/pages/tasks/components/TaskManager';

export default function ClientOverview({ client, team, base, formOptions }) {
    const { can: allowed } = usePermissions();
    const { formatDate } = useDateFormatter();

    return (
        <div className="card-pad page-stack">
            <DetailList items={[
                { label: 'Website', value: client.website_url ? <a className="link" href={client.website_url} target="_blank" rel="noopener noreferrer">{client.website_url}</a> : 'Not set' },
                { label: 'Client since', value: formatDate(client.created_at) },
                allowed('operations.tasks.view') && { label: 'Open tasks', value: `${client.open_tasks_count} of ${client.tasks_count}` },
                allowed('operations.documents.view') && { label: 'Documents', value: client.documents_count },
            ]} />
            <div className="grid-two divided">
                {allowed('operations.tasks.view') && <Card title="Open tasks" flat>
                    <TaskManager base={base} formOptions={formOptions} fixedFilters={{ client_id: client.id, open: 1 }} showClient={false} perPage={5} emptyCopy="No open tasks for this client." />
                </Card>}
                <div className="page-stack">
                    <Card title="Assigned team" flat>
                        <div className="list">
                            {team.length ? team.map((member) => (
                                <div className="list-row" key={member.id}><strong>{member.name}</strong><span className="muted">{member.role}</span></div>
                            )) : <p className="muted text-sm">Only workspace admins can access this client.</p>}
                        </div>
                    </Card>
                    {allowed('operations.client_activity.view') && <Card title="Recent activity" flat>
                        <ActivityFeed base={base} clientId={client.id} perPage={5} paginate={false} />
                    </Card>}
                </div>
            </div>
        </div>
    );
}
