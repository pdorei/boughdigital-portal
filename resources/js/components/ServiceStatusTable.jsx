import React from 'react';
import Badge from '@/components/ui/Badge';
import Table from '@/components/ui/Table';

const STATUS = { connected: ['connected', 'Connected'], not_connected: ['pending', 'Not connected'], problem: ['error', 'Has a problem'], untested: ['default', 'Not tested yet'], dry_run: ['dry_run', 'Test mode'], per_client: ['default', 'Set per client'] };

/** What each outside service does in the portal today. */
export default function ServiceStatusTable({ rows }) {
    return (
        <Table rows={rows} rowKey={(row) => row.name} columns={[
            { key: 'name', label: 'Service', render: (row) => <strong>{row.name}</strong> },
            { key: 'status', label: 'Status', render: (row) => <Badge status={STATUS[row.status][0]}>{STATUS[row.status][1]}</Badge> },
            { key: 'detail', label: 'What it does today' },
        ]} />
    );
}
