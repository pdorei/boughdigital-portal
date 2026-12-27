import { usePermissions } from '@/hooks/usePermissions';
import React from 'react';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import DetailList from '@/components/ui/DetailList';
import { formatNumber } from '@/utils/formatNumber';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import ActivityFeed from '@/pages/activity/components/ActivityFeed';
import SatisfactionCard from '@/pages/clients/components/SatisfactionCard';
import TaskManager from '@/pages/tasks/components/TaskManager';

export default function ClientOverview({ client, team, base, formOptions }) {
    const { can: allowed } = usePermissions();
    const { formatDate } = useDateFormatter();

    return (
        <div className="card-pad page-stack">
            <DetailList items={[
                { label: 'Website', value: client.website_url ? <a className="link" href={client.website_url} target="_blank" rel="noopener noreferrer">{client.website_url}</a> : 'Not set' },
                client.other_domains?.length && { label: 'Other domains', value: client.other_domains.join(', ') },
                { label: 'Client since', value: <>{formatDate(client.start_date || client.created_at)}{client.is_new ? ' (new)' : ''}</> },
                client.ended_at && { label: 'Ended', value: formatDate(client.ended_at) },
                { label: 'Team Leader', value: client.team_leader_problem ? <><Badge status="on_hold">Needs a Team Leader</Badge><span className="cell-sub">{client.team_leader_problem} Client emails stay on hold.</span></> : client.team_leader?.name },
                { label: 'Main writer', value: client.lead_writer?.name || 'Not assigned' },
                client.sales_type && { label: 'Type', value: client.sales_type },
                client.industry && { label: 'Industry', value: client.industry },
                client.country && { label: 'Country', value: client.country },
                client.monthly_word_allowance && { label: 'Words a month', value: formatNumber(client.monthly_word_allowance) },
                client.registration_number && { label: 'Business number', value: client.registration_number },
                client.phone && { label: 'Phone', value: client.phone },
                client.address && { label: 'Main address', value: client.address, block: true },
                client.mailing_address && { label: 'Mailing address', value: client.mailing_address, block: true },
                { label: 'Files and answers from the client', value: client.allow_uploads ? 'Allowed in the client portal' : 'Off' },
                client.delivery_method && { label: 'Published through', value: client.delivery_method },
                allowed('operations.tasks.view') && { label: 'Open tasks', value: `${client.open_tasks_count} of ${client.tasks_count}` },
                allowed('operations.documents.view') && { label: 'Documents', value: client.documents_count },
            ]} />
            <div className="grid-two divided">
                {allowed('operations.tasks.view') && <Card title="Open tasks" flat>
                    <TaskManager base={base} formOptions={formOptions} fixedFilters={{ client_id: client.id, open: 1 }} showClient={false} perPage={5} emptyCopy="No open tasks for this client." />
                </Card>}
                <div className="page-stack">
                    {allowed('reporting.satisfaction.view') && client.status !== 'archived' ? <SatisfactionCard client={client} /> : null}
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
