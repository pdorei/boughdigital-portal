import React, { useState } from 'react';
import { CalendarCheck, CalendarPlus, ExternalLink, UserPlus } from 'lucide-react';
import { getActionPlan } from '@/api/delivery';
import BarList from '@/components/charts/BarList';
import AssignWriterModal from '@/components/delivery/AssignWriterModal';
import WordsBar from '@/components/delivery/WordsBar';
import FilterBar from '@/components/forms/FilterBar';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';

const PAGE = 30;
const FLAGS = { overdue: 'Overdue', due_soon: 'Due soon' };

function fromUrl(name) {
    return new URLSearchParams(window.location.search).get(name) || '';
}

/** Where the work itself is. */
function linkOf(row, base) {
    if (['piece', 'event'].includes(row.kind)) return `${base}/editor/${row.article_id}`;
    if (['ranking', 'traffic'].includes(row.kind)) return `${base}/performance?client=${row.client_id}`;
    if (row.kind === 'task') return `${base}/tasks?search=${encodeURIComponent(row.title)}`;

    return `${base}/calendar?client=${row.client_id}`;
}

function ClientFigures({ client }) {
    const { satisfaction } = client;

    return (
        <div className="grid-two">
            <Card title="Words" padded><WordsBar words={client.words} /></Card>
            {satisfaction ? (
                <Card title={`Satisfaction: ${satisfaction.score ?? 'no data yet'}`} padded>
                    <BarList max={100} rows={satisfaction.inputs.map((input) => ({ label: input.label, value: input.value, note: `counts for ${input.weight}%` }))} />
                </Card>
            ) : null}
        </div>
    );
}

export default function ActionPlans({ base, action = null }) {
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const [tab, setTab] = useState(() => fromUrl('tab') || 'this_week');
    const [client, setClient] = useState(() => fromUrl('client'));
    const [shown, setShown] = useState(PAGE);
    const [assigning, setAssigning] = useState(null);
    const { feedback, notify } = useAction();
    const resource = useResource(() => getActionPlan(workspaceSlug, { tab, client_id: client }), [tab, client]);
    useLive('delivery', resource.reload);

    function choose(nextTab, nextClient) {
        setTab(nextTab);
        setClient(nextClient);
        setShown(PAGE);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', nextTab);
        if (nextClient) url.searchParams.set('client', nextClient);
        else url.searchParams.delete('client');
        window.history.replaceState(null, '', url);
    }

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={workspaceName} title="Action plans" description="Every piece, planned entry and task by due date." action={action} />
            <Resource resource={resource} label="Loading action plan">
                {(plan) => (
                    <>
                        {plan.client ? (
                            <ClientFigures client={plan.client} />
                        ) : null}
                        <Card>
                            <div className="tabs" role="tablist" aria-label="Due dates">
                                {plan.tabs.map((item) => <button key={item.key} className={`tab${tab === item.key ? ' is-active' : ''}`} type="button" role="tab" aria-selected={tab === item.key} onClick={() => choose(item.key, client)}>{item.label} <span className="count-pill">{item.count}</span></button>)}
                            </div>
                            <div className="card-pad form-stack">
                                <FilterBar>
                                    <Select label="Client" value={client} onChange={(event) => choose(tab, event.target.value)} options={[{ value: '', label: 'All clients' }, ...plan.clients]} />
                                </FilterBar>
                                {plan.rows.length ? (
                                    <>
                                        <Table wide rows={plan.rows.slice(0, shown)} rowKey={(row) => row.id} rowClassName={(row) => (row.kind === 'reminder' ? 'row-attention' : null)} columns={[
                                            { key: 'title', label: 'Work', render: (row) => <><a className="client-link" href={linkOf(row, base)}>{row.title}</a><span className="cell-sub">{row.type}</span></> },
                                            { key: 'due', label: 'Due', cellClassName: 'cell-nowrap', render: (row) => <>{formatDate(row.due)}{row.flag ? <span className="cell-sub"><Badge status={row.flag}>{FLAGS[row.flag]}</Badge></span> : null}</> },
                                            { key: 'client', label: 'Client' },
                                            { key: 'owner', label: 'Owner', render: (row) => row.owner || <span className="table-muted">Nobody</span> },
                                            { key: 'status', label: 'Status', render: (row) => <Badge status={row.worse ? 'check' : row.done ? 'done' : row.kind === 'reminder' ? 'check' : 'in_progress'}>{row.status}</Badge> },
                                            { key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.title}`} actions={[
                                                { label: ['reminder', 'planned'].includes(row.kind) ? 'Plan content' : 'Open', icon: ['reminder', 'planned'].includes(row.kind) ? CalendarPlus : ExternalLink, href: linkOf(row, base) },
                                                row.can_assign ? { label: row.owner ? 'Change writer' : 'Assign', icon: UserPlus, onClick: () => setAssigning(row) } : null,
                                            ]} /> },
                                        ]} />
                                        {plan.rows.length > shown ? <div className="show-more"><Button variant="secondary" onClick={() => setShown(shown + PAGE)}>Show more ({plan.rows.length - shown} left)</Button></div> : null}
                                    </>
                                ) : <EmptyState icon={CalendarCheck} title="Nothing here" copy="No work is due in this period." />}
                            </div>
                        </Card>
                    </>
                )}
            </Resource>
            {assigning ? <AssignWriterModal pieceId={assigning.article_id} title={assigning.title} onClose={() => setAssigning(null)} onAssigned={(writer) => { setAssigning(null); notify(`Assigned to ${writer.name}.`); resource.reload(); }} /> : null}
        </div>
    );
}
