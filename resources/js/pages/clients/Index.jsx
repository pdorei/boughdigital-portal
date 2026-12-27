import React, { useState } from 'react';
import { Archive, Plus, ReceiptText, Repeat, Smile } from 'lucide-react';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import Toast from '@/components/ui/Toast';
import FilterBar from '@/components/forms/FilterBar';
import FormModal from '@/components/forms/FormModal';
import SearchInput from '@/components/forms/SearchInput';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import { followUpClient, getClientOptions, proposeToClient } from '@/api/clientProfile';
import { deleteClient, getClientFigures, getClients, updateClient } from '@/api/clients';
import StatsGrid from '@/components/ui/StatsGrid';
import { useResource } from '@/hooks/useResource';
import { formatMoney } from '@/utils/money';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';
import ClientTable from '@/pages/clients/components/ClientTable';

export default function ClientsIndex({ base }) {
    const { can } = usePermissions();
    const { options, workspaceName, workspaceSlug } = useWorkspace();
    const [feedback, setFeedback] = useState({ message: null, tone: 'success' });
    const list = usePaginatedList((params) => getClients(workspaceSlug, params), {
        initialFilters: { search: '', status: 'active', billing: '', team_leader: '' },
        syncUrl: true,
    });

    const figures = useResource(() => getClientFigures(workspaceSlug));
    const summary = figures.data?.summary;
    const choices = useResource(() => getClientOptions(workspaceSlug));
    const canAssign = Boolean(choices.data?.can_assign);
    const [assigning, setAssigning] = useState(null);

    async function run(action, successMessage, changedId = null) {
        try {
            await action();
            setFeedback({ message: successMessage, tone: 'success' });
            list.reload();
            figures.reload();
            if (changedId) list.highlight(changedId);
        } catch (error) {
            setFeedback({ message: error.message, tone: 'error' });
        }
    }

    return (
        <div className="page-stack">
            <PageHeader
                eyebrow={workspaceName}
                title="Clients" count={list.meta?.total}
                description="Client records, delivery status and the people who can work on them."
                action={can('clients.create') ? <Button icon={Plus} variant="accent" href={`${base}/clients/create`}>Add client</Button> : null}
            />
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {summary?.retainers !== undefined ? (
                <StatsGrid stats={[
                    { label: 'Per-piece work this month', value: formatMoney(summary.per_piece, 'AUD', 0), trend: 'Issued invoices, without GST', icon: ReceiptText, variant: 'blue' },
                    { label: 'Monthly retainers', value: formatMoney(summary.retainers, 'AUD', 0), trend: summary.retainers_missing_rate ? `${summary.retainers_missing_rate} without an exchange rate` : 'Active clients, in AUD', icon: Repeat, variant: 'emerald' },
                    { label: 'Average satisfaction', value: summary.satisfaction ?? '—', trend: summary.satisfaction == null ? 'No scores yet' : 'Out of 100', icon: Smile, variant: 'orange' },
                    { label: 'Archived clients', value: summary.archived, trend: 'Could be contacted again', icon: Archive, variant: 'indigo' },
                ]} />
            ) : null}
            <FilterBar>
                <SearchInput value={list.filters.search} onChange={(value) => list.setFilter('search', value)} placeholder="Search by name or website" />
                <Select
                    label="Status"
                    value={list.filters.status}
                    onChange={(event) => list.setFilter('status', event.target.value)}
                    options={[{ value: '', label: 'All statuses' }, { value: 'new', label: 'New (first 60 days)' }, ...(options.client_statuses || [])]}
                />
                {can('commercial.terms.view') ? <Select label="Billing" value={list.filters.billing} onChange={(event) => list.setFilter('billing', event.target.value)} options={[{ value: '', label: 'Any billing' }, { value: 'retainer', label: 'Retainer' }, { value: 'pay_per_piece', label: 'Pay per piece' }]} /> : null}
                {canAssign ? <Select label="Team Leader" value={list.filters.team_leader} onChange={(event) => list.setFilter('team_leader', event.target.value)} options={[{ value: '', label: 'Any' }, { value: 'missing', label: 'Needs a Team Leader' }]} /> : null}
            </FilterBar>
            {list.error ? <ErrorState title="Could not load clients" copy={list.error} /> : null}
            {list.loading ? <LoadingState label="Loading clients" /> : (
                <Card>
                    <ClientTable
                        clients={list.rows}
                        highlightKey={list.highlightKey}
                        base={base}
                        figures={figures.data?.clients || {}}
                        onAssign={canAssign ? setAssigning : null}
                        onFollowUp={can('inbox.outbox.create') ? (client) => run(() => followUpClient(workspaceSlug, client.id), 'The email is in the outbox for approval.') : null}
                        onPropose={can('sales.leads.create') ? (client) => run(() => proposeToClient(workspaceSlug, client.id), `${client.name} is in the proposal queue under Sales.`) : null}
                        onArchive={(client) => run(() => updateClient(workspaceSlug, client.id, { status: 'archived' }), `${client.name} archived.`, client.id)}
                        onRestore={(client) => run(() => updateClient(workspaceSlug, client.id, { status: 'active' }), `${client.name} restored.`, client.id)}
                        onDelete={(client) => run(() => deleteClient(workspaceSlug, client.id), `${client.name} deleted.`)}
                    />
                    <Pagination meta={list.meta} onPageChange={list.setPage} />
                </Card>
            )}
            {assigning ? (
                <FormModal
                    title={`Team Leader for ${assigning.name}`}
                    description="They approve every email to this client and get access to it."
                    fields={[{ name: 'team_leader_id', label: 'Team Leader', type: 'select', value: assigning.team_leader_problem ? '' : assigning.team_leader_id, options: [{ value: '', label: choices.data.team_leaders.length ? 'Not assigned' : 'No active Team Leaders in this workspace' }, ...choices.data.team_leaders] }]}
                    onClose={() => setAssigning(null)}
                    onSubmit={async (values) => {
                        await updateClient(workspaceSlug, assigning.id, { team_leader_id: values.team_leader_id || null });
                        setAssigning(null);
                        setFeedback({ message: 'Team Leader saved.', tone: 'success' });
                        list.reload();
                        list.highlight(assigning.id);
                    }}
                />
            ) : null}
        </div>
    );
}
