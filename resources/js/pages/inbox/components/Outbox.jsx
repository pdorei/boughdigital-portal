import React, { useState } from 'react';
import { Eye, MailPlus, Pause, Pencil, Send } from 'lucide-react';
import { composeEmail, getOutbox } from '@/api/inbox';
import FilterBar from '@/components/forms/FilterBar';
import FormModal from '@/components/forms/FormModal';
import Select from '@/components/forms/Select';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useClientChoices } from '@/hooks/useClientChoices';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { usePermissions } from '@/hooks/usePermissions';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import EmailDialog, { DELIVERY, TEST_MODE, emailFields } from '@/pages/inbox/components/EmailDialog';
import Releases from '@/pages/inbox/components/Releases';

const FILTERS = [{ value: '', label: 'All emails' }, { value: 'waiting', label: 'Waiting' }, { value: 'owner_review', label: 'Waiting for the Super Admin' }, { value: 'approved', label: 'Approved' }, { value: 'held', label: 'Held' }, { value: 'sent', label: 'Sent' }, { value: 'simulated', label: 'Simulated, not sent' }, { value: 'cancelled', label: 'Cancelled' }];

export default function Outbox({ base, onChanged = null }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const clients = useClientChoices(can('inbox.outbox.create'));
    const [modal, setModal] = useState(null);
    const list = usePaginatedList((params) => getOutbox(workspaceSlug, params), { initialFilters: { status: '' }, perPage: 25 });
    useLive('outbox', list.reload);

    function saved(email) {
        list.replaceRow(email);
        onChanged?.();
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Releases base={base} />
            {list.rows[0]?.live === false ? <p className="notice notice-warning" role="status">{TEST_MODE}</p> : null}
            <FilterBar>
                <Select label="Status" value={list.filters.status} onChange={(event) => list.setFilter('status', event.target.value)} options={FILTERS} />
                {can('inbox.outbox.create') ? <Button icon={MailPlus} variant="accent" onClick={() => setModal({ type: 'compose' })}>Write email</Button> : null}
            </FilterBar>
            {list.error ? <ErrorState title="Could not load the outbox" copy={list.error} /> : null}
            {list.loading ? <LoadingState label="Loading outbox" /> : list.rows.length ? (
                <>
                    <Table wide highlightKey={list.highlightKey} rows={list.rows} rowKey={(email) => email.id} columns={[
                        { key: 'subject', label: 'Subject', render: (email) => <><button type="button" className="client-link link-button" onClick={() => setModal({ type: 'view', email })}>{email.subject}</button><span className="cell-sub">To {email.to}</span></> },
                        { key: 'client', label: 'Client', render: (email) => <a className="table-muted" href={`${base}/clients/${email.client.slug}`}>{email.client.name}</a> },
                        { key: 'status', label: 'Status', render: (email) => <><Badge status={email.status}>{email.status_label}</Badge>{email.held_reason ? <span className="cell-sub">{email.held_reason}</span> : null}{DELIVERY[email.delivery] ? <span className="cell-sub">{DELIVERY[email.delivery]}</span> : null}{email.portal_at ? <span className="cell-sub">Answered in the client portal, {formatDateTime(email.portal_at)}</span> : null}</> },
                        { key: 'approval', label: 'Approval', render: (email) => (email.approval ? `${email.approval.by}, ${formatDateTime(email.approval.at)}` : <span className="table-muted">{email.status === 'cancelled' ? 'Not needed' : email.status === 'owner_review' ? 'Needs a Super Admin first' : email.team_leader ? `Needs ${email.team_leader}` : email.team_leader_problem}</span>) },
                        { key: 'created_at', label: 'Written', cellClassName: 'cell-nowrap', render: (email) => formatDateTime(email.created_at) },
                        { key: 'actions', label: 'Actions', render: (email) => (
                            <RowActions label={`Open actions for ${email.subject}`} actions={[
                                { label: 'View', icon: Eye, onClick: () => setModal({ type: 'view', email }) },
                                email.can.edit ? { label: 'Edit', icon: Pencil, onClick: () => setModal({ type: 'edit', email }) } : null,
                                email.can.hold ? { label: 'Hold', icon: Pause, onClick: () => setModal({ type: 'hold', email }) } : null,
                            ]} />
                        ) },
                    ]} />
                    <Pagination meta={list.meta} onPageChange={list.setPage} />
                </>
            ) : <EmptyState icon={Send} title="No emails here" copy="Replies, notices and reminders to clients appear here before they are sent." />}
            {modal?.type === 'compose' ? (
                <FormModal title="Write to a client" description="The client's Team Leader approves it before it is sent." wide submitLabel="Add to outbox" fields={[{ name: 'client_id', label: 'Client', type: 'select', options: [{ value: '', label: 'Choose a client' }, ...clients] }, ...emailFields()]} onClose={() => setModal(null)} onSubmit={async (values) => {
                    await composeEmail(workspaceSlug, values);
                    setModal(null);
                    notify('Email added. It is waiting for approval.');
                    list.reload();
                    onChanged?.();
                }} />
            ) : null}
            {modal?.email ? <EmailDialog modal={modal} setModal={setModal} busy={busy} run={run} notify={notify} onSaved={saved} /> : null}
        </div>
    );
}
