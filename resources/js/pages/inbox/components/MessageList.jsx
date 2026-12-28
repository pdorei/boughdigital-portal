import React, { useState } from 'react';
import { AtSign, Inbox, Plus, User } from 'lucide-react';
import { addMessage, getMessageOwners, getMessages } from '@/api/inbox';
import Checkbox from '@/components/forms/Checkbox';
import FilterBar from '@/components/forms/FilterBar';
import FormModal from '@/components/forms/FormModal';
import Select from '@/components/forms/Select';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useClientChoices } from '@/hooks/useClientChoices';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { refreshNavBadges } from '@/hooks/useNavBadges';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import { waitingTime } from '@/utils/date';
import MessageDrawer, { ANSWER } from '@/pages/inbox/components/MessageDrawer';

/** The home page links straight to the messages that wait for a decision. */
const fromUrl = () => (new URLSearchParams(window.location.search).get('to_decide') === '1' ? { status: '', to_decide: '1' } : {});

export const STATUSES = [{ value: 'open', label: 'Open' }, { value: 'pending', label: 'Reply waiting for approval' }, { value: 'replied', label: 'Answered' }, { value: 'closed', label: 'Closed' }];

export default function MessageList({ base }) {
    const { can } = usePermissions();
    const { options, workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { feedback, notify } = useAction();
    const clients = useClientChoices(can('workspace.clients.view'));
    const [openId, setOpenId] = useState(() => Number(new URLSearchParams(window.location.search).get('message')) || null);
    const [adding, setAdding] = useState(false);
    const list = usePaginatedList((params) => getMessages(workspaceSlug, params), { initialFilters: { status: 'open', category: '', needs_review: '', to_decide: '', assigned_to: '', ...fromUrl() }, perPage: 25 });
    // Only for people who see every message; others get an empty list.
    const owners = useResource(() => getMessageOwners(workspaceSlug));
    const reload = () => { list.reload(); owners.reload(); refreshNavBadges(); };
    useLive('inbox', reload);

    function close() {
        setOpenId(null);
        // A link to one message (?message=5) is done, so a reload does not open it again.
        const url = new URL(window.location.href);
        url.searchParams.delete('message');
        window.history.replaceState(null, '', url);
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <FilterBar>
                <Select label="Status" value={list.filters.status} onChange={(event) => list.setFilter('status', event.target.value)} options={[{ value: '', label: 'Any status' }, ...STATUSES]} />
                <Select label="Category" value={list.filters.category} onChange={(event) => list.setFilter('category', event.target.value)} options={[{ value: '', label: 'All categories' }, ...options.inbox_categories]} />
                {owners.data?.length ? <Select label="Person" value={list.filters.assigned_to} onChange={(event) => list.setFilter('assigned_to', event.target.value)} options={[{ value: '', label: 'Everyone' }, ...owners.data.map((person) => ({ value: person.value, label: `${person.label} (${person.open} open)` }))]} /> : null}
                <Checkbox checked={list.filters.needs_review === '1'} onChange={(event) => list.setFilter('needs_review', event.target.checked ? '1' : '')}>Needs a check</Checkbox>
                <Checkbox checked={list.filters.to_decide === '1'} onChange={(event) => list.setFilter('to_decide', event.target.checked ? '1' : '')}>Needs a decision</Checkbox>
                {can('inbox.messages.create') ? <Button icon={Plus} variant="accent" onClick={() => setAdding(true)}>Add message</Button> : null}
            </FilterBar>
            {list.error ? <ErrorState title="Could not load messages" copy={list.error} /> : null}
            {list.loading ? <LoadingState label="Loading messages" /> : list.rows.length ? (
                <>
                    <Table wide rows={list.rows} rowKey={(row) => row.id} columns={[
                        { key: 'from', label: 'From', render: (row) => <><button className="client-link link-button" type="button" onClick={() => setOpenId(row.id)}>{row.from}</button>{row.from_address ? <span className="cell-sub break-all">{row.from_address}</span> : null}<span className="cell-sub">{row.excerpt}</span></> },
                        { key: 'client', label: 'Client or lead', render: (row) => row.client?.name || row.lead?.company || <span className="table-muted">Not linked</span> },
                        { key: 'category', label: 'Category', render: (row) => <>{(row.needs_review ? <Badge status="needs_review">Check category</Badge> : <Badge status={row.category}>{row.category_label || 'Not sorted'}</Badge>)}{row.to_decide ? <span className="cell-sub">Waiting for a decision</span> : null}{row.answer ? <span className="cell-sub">{ANSWER[row.answer]}</span> : null}</> },
                        { key: 'assignee', label: 'Owner', render: (row) => <>{row.assignee?.name || <span className="table-muted">Nobody</span>}{row.routing_note ? <span className="cell-sub">{row.routing_note}</span> : null}</> },
                        { key: 'channel', label: 'Channel' },
                        { key: 'received_at', label: 'Received', cellClassName: 'cell-nowrap', render: (row) => <>{formatDateTime(row.received_at)}{['open', 'pending'].includes(row.status) ? <span className="cell-sub">Waiting {waitingTime(row.received_at)}</span> : null}</> },
                    ]} />
                    <Pagination meta={list.meta} onPageChange={list.setPage} />
                </>
            ) : <EmptyState icon={Inbox} title="No messages here" copy="Portal requests arrive by themselves. Add messages from other channels by hand." />}
            {openId ? <MessageDrawer id={openId} base={base} clients={clients} onClose={close} onChanged={reload} /> : null}
            {adding ? (
                <FormModal
                    title="Add message"
                    description="Record a message that arrived outside the portal."
                    fields={[
                        { name: 'channel', label: 'Channel', type: 'select', options: options.message_channels.filter((channel) => channel.value !== 'portal' && channel.value !== 'upwork'), value: 'email', half: true },
                        { name: 'client_id', label: 'Client', type: 'select', options: [{ value: '', label: 'Not a client' }, ...clients], half: true },
                        { name: 'from_name', label: 'From', icon: User, required: true, half: true },
                        { name: 'from_address', label: 'Email address', type: 'email', icon: AtSign, half: true },
                        { name: 'body', label: 'Message', type: 'textarea', rows: 8 },
                    ]}
                    submitLabel="Add message"
                    onClose={() => setAdding(false)}
                    onSubmit={async (values) => {
                        await addMessage(workspaceSlug, values);
                        setAdding(false);
                        notify('Message added.');
                        reload();
                    }}
                />
            ) : null}
        </div>
    );
}
