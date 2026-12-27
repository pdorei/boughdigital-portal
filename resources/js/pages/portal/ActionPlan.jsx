import React from 'react';
import { getClientActionPlan } from '@/api/clientPortal';
import WordsBar from '@/components/delivery/WordsBar';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePortalClient } from '@/hooks/usePortalClient';
import { useResource } from '@/hooks/useResource';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';

const FLAGS = { overdue: 'Overdue', due_soon: 'Due soon' };

function Rows({ rows, empty, showOwner }) {
    const { formatDate } = useDateFormatter();
    if (!rows.length) return <p className="muted">{empty}</p>;

    return (
        <Table rows={rows} rowKey={(row) => row.id} columns={[
            { key: 'title', label: 'Work', render: (row) => <><strong>{row.title}</strong><span className="cell-sub">{row.type}</span></> },
            { key: 'due', label: 'Due', cellClassName: 'cell-nowrap', render: (row) => <>{formatDate(row.due)}{row.flag ? <span className="cell-sub"><Badge status={row.flag}>{FLAGS[row.flag]}</Badge></span> : null}</> },
            ...(showOwner ? [{ key: 'writer', label: 'Who', render: (row) => row.writer || '—' }] : []),
            { key: 'status', label: 'Status', render: (row) => <Badge status={row.done ? 'done' : 'in_progress'}>{row.status}</Badge> },
        ]} />
    );
}

export default function ClientActionPlan() {
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { clientId, clientName } = usePortalClient();
    const resource = useResource(() => getClientActionPlan(workspaceSlug, clientId));
    useLive(clientId ? `client:${clientId}` : null, resource.reload);

    return (
        <div className="page-stack">
            <PageHeader eyebrow={clientName || workspaceName} title="Action plan" description="What is coming up this month and in the next two." />
            <Resource resource={resource} label="Loading action plan">
                {(plan) => (
                    <>
                        <Card title="Words" padded><WordsBar words={plan.words} /></Card>
                        {plan.overdue.length ? <Card title="Later than planned" padded><Rows rows={plan.overdue} showOwner={plan.show_owner} /></Card> : null}
                        <Card title="Next up" padded><Rows rows={plan.next} empty="Nothing is waiting." showOwner={plan.show_owner} /></Card>
                        {plan.months.map((month) => <Card title={month.label} key={month.label} padded><Rows rows={month.rows} empty="Nothing planned yet." showOwner={plan.show_owner} /></Card>)}
                    </>
                )}
            </Resource>
        </div>
    );
}
