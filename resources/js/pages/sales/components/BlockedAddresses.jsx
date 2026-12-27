import React, { useState } from 'react';
import { Ban, Plus, Undo2 } from 'lucide-react';
import { blockAddress, getBlockedAddresses, unblockAddress } from '@/api/sales';
import FormModal from '@/components/forms/FormModal';
import SearchInput from '@/components/forms/SearchInput';
import Button from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';

const REASONS = { unsubscribed: 'Unsubscribed', bounced: 'Email came back', blocked: 'Blocked by us' };

/** Addresses and domains that never get a sales email. */
export default function BlockedAddresses() {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { feedback, notify, run } = useAction();
    const list = usePaginatedList((params) => getBlockedAddresses(workspaceSlug, params), { initialFilters: { search: '' }, perPage: 25 });
    const [adding, setAdding] = useState(false);

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="between-row">
                <SearchInput value={list.filters.search} onChange={(value) => list.setFilter('search', value)} placeholder="Search an address" />
                {can('sales.schedule.update') ? <Button icon={Plus} variant="accent" onClick={() => setAdding(true)}>Block an address</Button> : null}
            </div>
            {list.error ? <ErrorState title="Could not load the list" copy={list.error} /> : null}
            {list.loading ? <LoadingState label="Loading blocked addresses" /> : list.rows.length ? (
                <>
                    <Table rows={list.rows} rowKey={(row) => row.id} columns={[
                        { key: 'address', label: 'Address', cellClassName: 'cell-break', render: (row) => <>{row.address}{row.address.startsWith('@') ? <span className="cell-sub">Everyone at this domain</span> : null}</> },
                        { key: 'reason', label: 'Reason', render: (row) => <>{REASONS[row.reason] || row.reason}{row.note ? <span className="cell-sub">{row.note}</span> : null}</> },
                        { key: 'since', label: 'Since', cellClassName: 'cell-nowrap', render: (row) => formatDate(row.since) },
                        {
                            key: 'actions', label: 'Actions', render: (row) => (row.removable ? <RowActions label={`Open actions for ${row.address}`} actions={[{
                                label: 'Allow again', icon: Undo2, variant: 'danger',
                                confirm: { title: `Allow emails to ${row.address}?`, description: 'Emails that were cancelled stay cancelled.', confirmLabel: 'Allow again' },
                                onClick: async () => { if (await run(() => unblockAddress(workspaceSlug, row.id), 'Emails are allowed again.')) list.reload(); },
                            }]} /> : null),
                        },
                    ]} />
                    <Pagination meta={list.meta} onPageChange={list.setPage} />
                </>
            ) : <EmptyState icon={Ban} title="Nothing is blocked" copy="People who unsubscribe and addresses that do not exist are added here by themselves." />}
            {adding ? (
                <FormModal
                    title="Block an address"
                    description="No sales email goes there any more. Emails that are waiting are cancelled."
                    fields={[{ name: 'address', label: 'Email address, or a whole domain such as example.com', required: true, maxLength: 255 }, { name: 'note', label: 'Reason', required: true, maxLength: 300 }]}
                    submitLabel="Block"
                    onClose={() => setAdding(false)}
                    onSubmit={async (values) => {
                        await blockAddress(workspaceSlug, values);
                        setAdding(false);
                        notify('Address blocked.');
                        list.reload();
                    }}
                />
            ) : null}
        </div>
    );
}
