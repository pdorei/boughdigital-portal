import React from 'react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import DisplayField from '@/components/forms/DisplayField';
import { checkUpworkRead, runUpworkRead } from '@/api/upwork';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';

/** What the Upwork connection may do now, and what to do when something is off. */
export default function ConnectionStatus({ data, onChanged }) {
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, run } = useAction();

    async function act(action) {
        await run(action, (response) => response.message);
        // A refusal is stored as well, so the list is read again either way.
        onChanged();
    }

    return (
        <Card title="Connection and capabilities">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="card-pad form-stack">
                {data.last_error ? <div className="notice notice-warning">{data.last_error} <a className="strong-link" href="/admin/connections">Open Connections</a></div> : null}
                <div className="field-grid">
                    <DisplayField label="Upwork">{data.test_data ? 'Test data' : data.connected ? 'Connected' : 'Not connected'}</DisplayField>
                    <DisplayField label="Access token renews before">{formatDateTime(data.access_expires_at, 'Not connected')}</DisplayField>
                    <DisplayField label="Connect again before">{formatDateTime(data.refresh_expires_at, 'Not connected')}</DisplayField>
                    <DisplayField label="Schema check">{data.schema.checked_at ? `${{ passed: 'Passed', missing: 'A field is missing', unchecked: 'Not fully checked' }[data.schema.state]}, ${formatDateTime(data.schema.checked_at)}` : 'Not done in the last 24 hours'}</DisplayField>
                    <DisplayField label="Calls today">{`${data.calls.used} used, ${data.calls.left} left of ${data.calls.limit}`}</DisplayField>
                    <DisplayField label="Kept for people">{`${data.calls.reserved} calls a day`}</DisplayField>
                </div>
            </div>
            <Table
                rowKey={(row) => row.name}
                rows={data.capabilities}
                columns={[
                    { key: 'label', label: 'What', render: (row) => <><strong>{row.label}</strong>{row.permission ? <div className="muted text-sm">Upwork permission: {row.permission}</div> : null}</> },
                    { key: 'on', label: 'State', render: (row) => <Badge status={row.on ? 'active' : 'inactive'}>{row.on ? 'On' : 'Off'}</Badge> },
                    { key: 'reason', label: 'Why, and what to do', render: (row) => <>{row.reason || 'Ready to use.'}{row.last_error ? <div className="field-error">Last problem: {row.last_error}</div> : null}</> },
                    { key: 'last_run_at', label: 'Last read', render: (row) => (row.permission ? formatDateTime(row.last_run_at, 'Never') : '') },
                    {
                        key: 'actions',
                        label: '',
                        render: (row) => {
                            if (row.can_check) return <Button variant="secondary" disabled={busy} onClick={() => act(() => checkUpworkRead(row.name))}>Check access</Button>;

                            return row.on && row.permission ? <Button variant="secondary" disabled={busy} onClick={() => act(() => runUpworkRead(row.name))}>Read now</Button> : null;
                        },
                    },
                ]}
            />
        </Card>
    );
}
