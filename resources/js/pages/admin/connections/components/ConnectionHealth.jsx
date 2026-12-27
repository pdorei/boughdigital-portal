import React, { useState } from 'react';
import { Activity, History, RefreshCw } from 'lucide-react';
import { getConnectionHistory, retryConnection, testConnection } from '@/api/platformSettings';
import ConnectionHistory from '@/components/ConnectionHistory';
import DisplayField from '@/components/forms/DisplayField';
import Button from '@/components/ui/Button';
import { useDateFormatter } from '@/hooks/useDateFormatter';

/** When a service last worked, was tested or failed, and what can be done about it. Every connection uses this. */
export default function ConnectionHealth({ connection, usable, onResult }) {
    const { formatDateTime } = useDateFormatter();
    const [busy, setBusy] = useState(null);
    const [history, setHistory] = useState(false);

    async function run(name, action) {
        setBusy(name);
        try {
            const response = await action(connection.provider);
            onResult(response.data || null, response.message, response.ok !== false);
        } catch (apiError) {
            onResult(null, apiError.message, false);
        } finally {
            setBusy(null);
        }
    }

    return (
        <>
            {connection.last_error ? <div className="notice notice-warning">{connection.last_error}{connection.last_error_at ? ` (${formatDateTime(connection.last_error_at)})` : ''}</div> : null}
            <div className="field-grid">
                <DisplayField label={connection.can_retry ? 'Last successful sync' : 'Last worked'}>{formatDateTime(connection.last_success_at, 'Not yet')}</DisplayField>
                {connection.can_test ? <DisplayField label="Last test">{formatDateTime(connection.last_tested_at, 'Never')}</DisplayField> : null}
            </div>
            <div className="inline-actions action-group-end">
                {connection.can_test && usable ? <Button icon={Activity} variant="secondary" onClick={() => run('test', testConnection)} loading={busy === 'test'} disabled={busy !== null}>Test connection</Button> : null}
                {connection.can_retry && usable ? <Button icon={RefreshCw} variant="secondary" onClick={() => run('sync', retryConnection)} loading={busy === 'sync'} disabled={busy !== null}>{connection.last_error ? 'Try again' : 'Sync now'}</Button> : null}
                <Button icon={History} variant="secondary" onClick={() => setHistory(true)}>History</Button>
            </div>
            {history ? <ConnectionHistory title={connection.label} load={() => getConnectionHistory(connection.provider)} onClose={() => setHistory(false)} /> : null}
        </>
    );
}

/** Connected only once the service itself has answered. */
export function connectionStatus(connection) {
    if (connection.needs_reconnect) return ['error', connection.oauth ? 'Needs reconnection' : 'Has a problem'];
    if (!connection.connected || (connection.oauth && !connection.account_name)) return ['disconnected', 'Not connected'];
    if (connection.last_error) return ['error', 'Has a problem'];
    if (!connection.oauth && !connection.last_success_at && !connection.last_tested_at) return ['pending', 'Not tested yet'];

    return ['connected', 'Connected'];
}
