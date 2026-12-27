import React from 'react';
import { getTeamOverview } from '@/api/delivery';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useLive } from '@/hooks/useLive';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import WaitingEmails from '@/pages/inbox/components/WaitingEmails';
import { formatNumber } from '@/utils/formatNumber';

const late = (row) => (row.late ? <Badge status="overdue">{row.late} late</Badge> : <span className="table-muted">None</span>);

/** What reached the Team Leader, their clients this month and their writers this week. */
export default function TeamOverview({ base }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDate, formatDateTime } = useDateFormatter();
    const resource = useResource(() => getTeamOverview(workspaceSlug));
    useLive('delivery', resource.reload);

    return (
        <Resource resource={resource} label="Loading your team">
            {(data) => (
                <>
                    <Card title="Pieces to check" padded>
                        {data.reviews.length ? (
                            <Table rows={data.reviews} rowKey={(row) => row.id} columns={[
                                { key: 'title', label: 'Piece', render: (row) => <><a className="client-link" href={`${base}/editor/${row.id}`}>{row.title}</a><span className="cell-sub">{[row.client, row.writer].filter(Boolean).join(' · ')}</span></> },
                                { key: 'sent_at', label: 'Sent to you', cellClassName: 'cell-nowrap', render: (row) => <>{formatDateTime(row.sent_at)}{row.is_new ? <span className="cell-sub"><Badge status="new">Last 24 hours</Badge></span> : null}</> },
                                ...('ai_score' in data.reviews[0] ? [{ key: 'ai_score', label: 'AI score', render: (row) => (row.ai_score === null ? <span className="table-muted">Not scored</span> : <>{row.ai_score} of 100{row.ai_score_current ? null : <span className="cell-sub">Older version</span>}</>) }] : []),
                                { key: 'due', label: 'Due', cellClassName: 'cell-nowrap', render: (row) => formatDate(row.due, 'Not set') },
                            ]} />
                        ) : <p className="muted">Nothing is waiting for your edit.</p>}
                    </Card>
                    {can('inbox.outbox.approve') ? <WaitingEmails base={base} /> : null}
                    <div className="grid-two">
                        <Card title="Clients this month" padded>
                            {data.clients.length ? (
                                <Table rows={data.clients} rowKey={(row) => row.id} columns={[
                                    { key: 'name', label: 'Client', render: (row) => <a className="client-link" href={`${base}/clients/${row.slug}`}>{row.name}</a> },
                                    { key: 'words', label: 'Words', cellClassName: 'cell-nowrap', render: (row) => <>{formatNumber(row.words.delivered)}{row.words.expected ? <span className="cell-sub">of {formatNumber(row.words.expected)}</span> : null}</> },
                                    { key: 'open', label: 'Open' },
                                    { key: 'late', label: 'Late', render: late },
                                    ...('satisfaction' in data.clients[0] ? [{ key: 'satisfaction', label: 'Satisfaction', render: (row) => row.satisfaction ?? <span className="table-muted">No data</span> }] : []),
                                ]} />
                            ) : <p className="muted">No active clients yet.</p>}
                        </Card>
                        <Card title="Writers this week" padded>
                            {data.writers.length ? (
                                <Table rows={data.writers} rowKey={(row) => row.id} columns={[
                                    { key: 'name', label: 'Writer', render: (row) => <>{row.name}<span className="cell-sub">{row.score ? `Average score ${row.score}` : 'No scores yet'}</span></> },
                                    { key: 'hours', label: 'Hours', render: (row) => <>{row.planned_hours} planned<span className="cell-sub">{row.hours ? `of ${row.hours}` : 'Hours not set'}</span></> },
                                    { key: 'this_week', label: 'Due by Sunday' },
                                    { key: 'open', label: 'All open' },
                                    { key: 'late', label: 'Late', render: late },
                                ]} />
                            ) : <p className="muted">No writers work on your clients yet.</p>}
                        </Card>
                    </div>
                </>
            )}
        </Resource>
    );
}
