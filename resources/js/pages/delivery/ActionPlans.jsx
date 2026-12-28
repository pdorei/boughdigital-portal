import React, { useState } from 'react';
import { CalendarCheck, CalendarClock, CalendarPlus, ExternalLink, MessageSquare, Plus, UserPlus } from 'lucide-react';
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
import DateModal from '@/pages/delivery/components/DateModal';
import TaskFormModal from '@/pages/tasks/components/TaskFormModal';

const PAGE = 30;
const FLAGS = { overdue: 'Overdue', due_soon: 'Due soon' };

function fromUrl(name) {
    return new URLSearchParams(window.location.search).get(name) || '';
}

/** Where the work itself is. */
function linkOf(row, base) {
    if (['piece', 'event'].includes(row.kind)) return `${base}/editor/${row.article_id}`;
    if (['ranking', 'traffic'].includes(row.kind)) return `${base}/performance?client=${row.client_id}`;
    if (row.kind === 'task') return `${base}/tasks?task=${row.task_id}`;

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
    const [dating, setDating] = useState(null);
    const [adding, setAdding] = useState(false);
    const { feedback, notify } = useAction();
    const resource = useResource(() => getActionPlan(workspaceSlug, { tab, client_id: client }), [tab, client]);
    useLive(['delivery', 'tasks'], resource.reload);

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
            <PageHeader eyebrow={workspaceName} title="Action plans" description="Every piece, planned entry and task by due date." action={(
                <div className="inline-actions items-end">
                    {action}
                    {resource.data?.can_add_task ? <Button icon={Plus} variant="accent" onClick={() => setAdding(true)}>Add task</Button> : null}
                </div>
            )} />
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
                                            { key: 'title', label: 'Work', render: (row) => <><a className="client-link" href={linkOf(row, base)}>{row.title}</a><span className="cell-sub">{row.type}</span>{row.message_id ? <span className="cell-sub"><a className="link" href={`${base}/inbox?message=${row.message_id}`}>From a client message</a></span> : null}</> },
                                            { key: 'due', label: 'Due', cellClassName: 'cell-nowrap', render: (row) => <>{row.due ? formatDate(row.due) : <span className="table-muted">No due date</span>}{!row.due && row.publish ? <span className="cell-sub">Publishes {formatDate(row.publish)}</span> : null}{row.flag ? <span className="cell-sub"><Badge status={row.flag}>{FLAGS[row.flag]}</Badge></span> : null}</> },
                                            { key: 'client', label: 'Client' },
                                            { key: 'owner', label: 'Owner', render: (row) => row.owner || <span className="table-muted">Nobody</span> },
                                            { key: 'status', label: 'Status', render: (row) => <Badge status={row.worse ? 'check' : row.done ? 'done' : row.kind === 'reminder' ? 'check' : 'in_progress'}>{row.status}</Badge> },
                                            { key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.title}`} actions={[
                                                { label: ['reminder', 'planned'].includes(row.kind) ? 'Plan content' : 'Open', icon: ['reminder', 'planned'].includes(row.kind) ? CalendarPlus : ExternalLink, href: linkOf(row, base) },
                                                row.can_assign ? { label: row.owner ? 'Change writer' : 'Assign', icon: UserPlus, onClick: () => setAssigning(row) } : null,
                                                row.can_date ? { label: row.kind === 'piece' ? 'Set due date' : 'Assign and set due date', icon: CalendarClock, onClick: () => setDating(row) } : null,
                                                row.message_id ? { label: 'Open message', icon: MessageSquare, href: `${base}/inbox?message=${row.message_id}` } : null,
                                            ]} /> },
                                        ]} />
                                        {plan.rows.length > shown ? <div className="show-more"><Button variant="secondary" onClick={() => setShown(shown + PAGE)}>Show more ({plan.rows.length - shown} left)</Button></div> : null}
                                    </>
                                ) : <EmptyState icon={CalendarCheck} title="Nothing here" copy={tab === 'no_date' ? 'All open work has a due date.' : 'No work is due in this period.'} />}
                            </div>
                        </Card>
                    </>
                )}
            </Resource>
            {dating ? <DateModal row={dating} assignees={resource.data?.assignees || []} onClose={() => setDating(null)} onSaved={() => { setDating(null); notify('Saved.'); resource.reload(); }} /> : null}
            {adding ? <TaskFormModal clientRequired formOptions={{ clients: resource.data.clients, assignees: resource.data.assignees }} defaultClientId={client || null} onClose={() => setAdding(false)} onSaved={(task, message) => { setAdding(false); notify(task.due_date ? message : 'Task created. It is under No due date.'); resource.reload(); }} /> : null}
            {assigning ? <AssignWriterModal pieceId={assigning.article_id} title={assigning.title} onClose={() => setAssigning(null)} onAssigned={(writer) => { setAssigning(null); notify(`Assigned to ${writer.name}.`); resource.reload(); }} /> : null}
        </div>
    );
}
