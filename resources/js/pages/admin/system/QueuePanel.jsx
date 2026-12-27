import React from 'react';
import { RotateCcw, Trash2 } from 'lucide-react';
import { forgetFailedJob, getQueueHealth, retryFailedJob } from '@/api/queue';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import DetailList from '@/components/ui/DetailList';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';

const QUEUES = { default: 'Messages and notices', outreach: 'Sales emails', ai: 'Quality checks and proposals', reports: 'Reports and reminders', upwork: 'Upwork' };

/** Whether background work is moving, and what failed. */
export default function QueuePanel() {
    const health = useResource(getQueueHealth);
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, run } = useAction();
    const data = health.data;

    const act = async (action, message) => {
        if (await run(action, message)) health.reload();
    };

    if (health.error) return <ErrorState title="Could not load background work" copy={health.error} />;
    if (!data) return <LoadingState label="Loading background work" />;

    return (
        <>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Card title="Background work" padded action={data.driver === 'redis' ? <Button variant="secondary" href="/horizon">Open Horizon</Button> : null}>
                <DetailList items={[
                    ...data.processes.map((process) => ({ label: process.label, value: <><Badge status={process.ok ? 'active' : 'on_hold'}>{process.ok ? 'Running' : 'Not seen'}</Badge><span className="cell-sub">Last seen {formatDateTime(process.seen_at, 'never')}</span></> })),
                    ...data.queues.map((queue) => ({ label: QUEUES[queue.name] || queue.name, value: queue.waiting === null ? 'Not reachable' : `${queue.waiting} waiting` })),
                ]} />
            </Card>
            {data.failed_total ? (
                <Card title={`Failed work (${data.failed_total})`}>
                    <Table rows={data.failed} rowKey={(row) => row.id} columns={[
                        { key: 'job', label: 'Work', render: (row) => <>{row.job}<span className="cell-sub">{row.workspace || 'Platform'}</span></> },
                        { key: 'reason', label: 'Error', cellClassName: 'cell-break' },
                        { key: 'failed_at', label: 'When', cellClassName: 'cell-nowrap', render: (row) => formatDateTime(row.failed_at) },
                        { key: 'actions', label: 'Actions', render: (row) => (
                            <RowActions label={`Open actions for ${row.job}`} actions={[
                                { label: 'Try again', icon: RotateCcw, disabled: busy, onClick: () => act(() => retryFailedJob(row.id), 'Back in the queue.') },
                                { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: 'Delete this failed work?', description: 'It will not be tried again.', confirmLabel: 'Delete' }, onClick: () => act(() => forgetFailedJob(row.id), 'Deleted.') },
                            ]} />
                        ) },
                    ]} />
                </Card>
            ) : null}
        </>
    );
}
