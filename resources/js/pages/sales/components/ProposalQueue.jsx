import React, { useState } from 'react';
import { FileText } from 'lucide-react';
import { getPipeline } from '@/api/sales';
import Badge from '@/components/ui/Badge';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import LeadDrawer from '@/pages/sales/components/LeadDrawer';

export default function ProposalQueue({ choices }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const list = usePaginatedList((params) => getPipeline(workspaceSlug, params), { perPage: 25 });
    useLive('sales', list.reload);
    const [openId, setOpenId] = useState(null);

    if (list.error) return <ErrorState title="Could not load proposals" copy={list.error} />;
    if (list.loading) return <LoadingState label="Loading proposals" />;

    return (
        <>
            {list.rows.length ? (
                <>
                    <Table rows={list.rows} rowKey={(row) => row.id} columns={[
                        { key: 'company', label: 'Company', render: (row) => <><button className="client-link link-button" type="button" onClick={() => setOpenId(row.lead_id)}>{row.company}</button><span className="cell-sub">{row.website || 'No website'}</span></> },
                        { key: 'type', label: 'Source', render: (row) => row.type || '—' },
                        { key: 'stage', label: 'Stage', render: (row) => <><Badge status={row.stage}>{row.stage_label}</Badge>{row.simulated ? <span className="cell-sub">Email simulated, not sent</span> : null}{row.note ? <span className="cell-sub">{row.note}</span> : null}</> },
                        { key: 'progress', label: 'Progress', render: (row) => (row.progress === null ? <span className="table-muted">Stopped</span> : <progress className="progress" value={row.progress} max="100" aria-label={`${row.company}: ${row.progress}%`} />) },
                        { key: 'contact', label: 'Contact', render: (row) => ({ email: 'Email', form: 'Contact form' }[row.contact] || <span className="table-muted">Not found</span>) },
                        { key: 'updated_at', label: 'Updated', cellClassName: 'cell-nowrap', render: (row) => formatDateTime(row.updated_at) },
                    ]} />
                    <Pagination meta={list.meta} onPageChange={list.setPage} />
                </>
            ) : <EmptyState icon={FileText} title="The queue is empty" copy="Add a lead or import a list. Leads wait here until they are written to." />}
            {openId ? <LeadDrawer id={openId} choices={choices} onClose={() => setOpenId(null)} onChanged={list.reload} onDeleted={() => { setOpenId(null); list.reload(); }} /> : null}
        </>
    );
}
