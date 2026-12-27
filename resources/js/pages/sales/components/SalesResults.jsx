import React, { useState } from 'react';
import { Download } from 'lucide-react';
import { getSalesResults, salesResultsFile } from '@/api/sales';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import Resource from '@/components/ui/Resource';
import Table from '@/components/ui/Table';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';

const STEPS = { opened: 'Proposal seen', replied: 'Replied', meeting: 'Meeting', won: 'Won' };

/** How many of the leads we wrote to took each step. */
export default function SalesResults() {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const [days, setDays] = useState('90');
    const resource = useResource(() => getSalesResults(workspaceSlug, days), [days]);

    return (
        <div className="form-stack">
            <div className="between-row">
                <Select label="First contact in" value={days} onChange={(event) => setDays(event.target.value)} options={[{ value: '30', label: 'The last 30 days' }, { value: '90', label: 'The last 90 days' }, { value: '365', label: 'The last year' }]} />
                {can('sales.leads.import') ? <Button icon={Download} variant="secondary" href={salesResultsFile(workspaceSlug, days)}>Download as CSV</Button> : null}
            </div>
            <Resource resource={resource} label="Loading results">
                {(rows) => (
                    <Table rows={rows} rowKey={(row) => row.type} columns={[
                        { key: 'type', label: 'Sales type', render: (row) => (row.type === 'All types' ? <strong>{row.type}</strong> : row.type) },
                        { key: 'contacted', label: 'Contacted', render: (row) => formatNumber(row.contacted) },
                        ...Object.entries(STEPS).map(([key, label]) => ({ key, label, render: (row) => <>{row.rates[key] === null ? '—' : `${row.rates[key]}%`}<span className="cell-sub">{formatNumber(row[key])}</span></> })),
                    ]} />
                )}
            </Resource>
            <p className="muted text-sm">Each share is of the leads we contacted. The portal counts visits to the proposal page, not opened emails.</p>
        </div>
    );
}
