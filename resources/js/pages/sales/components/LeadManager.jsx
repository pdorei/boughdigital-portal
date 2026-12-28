import React, { useState } from 'react';
import { Download, FileUp, KanbanSquare, List, Plus, Users } from 'lucide-react';
import { createLead, getLeadBoard, getLeads, leadsFile } from '@/api/sales';
import FilterBar from '@/components/forms/FilterBar';
import FormModal from '@/components/forms/FormModal';
import SearchInput from '@/components/forms/SearchInput';
import Select from '@/components/forms/Select';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import Resource from '@/components/ui/Resource';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import LeadDrawer from '@/pages/sales/components/LeadDrawer';
import LeadImportModal from '@/pages/sales/components/LeadImportModal';
import { leadFields } from '@/pages/sales/components/leadFields';
import { useLeadChecks } from '@/pages/sales/components/useLeadChecks';
import { formatNumber } from '@/utils/formatNumber';
import { formatMoney } from '@/utils/money';

export default function LeadManager({ choices, onChoicesChanged }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { feedback, notify } = useAction();
    const [view, setView] = useState('table');
    const [openId, setOpenId] = useState(null);
    const [modal, setModal] = useState(null);
    const checks = useLeadChecks((id) => { closeCreate(); setOpenId(id); });
    const closeCreate = () => { setModal(null); checks.reset(); };
    const list = usePaginatedList((params) => getLeads(workspaceSlug, params), {
        initialFilters: { search: '', status: '', sales_type_id: '', country: '', contact: '', category: '', tier: '', sort: '' }, perPage: 25,
    });
    const { search, sales_type_id: type, country, contact, category, tier } = list.filters;
    const board = useResource(() => (view === 'board' ? getLeadBoard(workspaceSlug, { search, sales_type_id: type, country, contact, category, tier }) : Promise.resolve({ data: null })), [view, search, type, country, contact, category, tier]);
    useLive('sales', () => (view === 'board' ? board : list).reload());
    const filter = (name) => (event) => list.setFilter(name, event.target.value);
    const reload = () => {
        list.reload();
        if (view === 'board') board.reload();
    };

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <FilterBar>
                <SearchInput value={search} onChange={(value) => list.setFilter('search', value)} placeholder="Search company, website, industry or city" />
                {view === 'table' ? <Select label="Status" value={list.filters.status} onChange={filter('status')} options={[{ value: '', label: 'Any status' }, ...choices.statuses]} /> : null}
                <Select label="Sales type" value={type} onChange={filter('sales_type_id')} options={[{ value: '', label: 'All types' }, ...choices.types]} />
                <Select label="Country" value={country} onChange={filter('country')} options={[{ value: '', label: 'All countries' }, ...choices.countries.map((name) => ({ value: name, label: name }))]} />
                <Select label="Category" value={category} onChange={filter('category')} options={[{ value: '', label: 'All categories' }, ...choices.categories.map((name) => ({ value: name, label: name }))]} />
                <Select label="Priority" value={tier} onChange={filter('tier')} options={[{ value: '', label: 'Any priority' }, { value: '1', label: 'Tier 1 (score 40 or more)' }, { value: '2', label: 'Tier 2 (score 25 to 39)' }, { value: '3', label: 'Tier 3 (score below 25)' }]} />
                {view === 'table' ? <Select label="Sort by" value={list.filters.sort} onChange={filter('sort')} options={[{ value: '', label: 'Last change' }, { value: 'priority', label: 'Priority, highest first' }]} /> : null}
                <Select label="Contact" value={contact} onChange={filter('contact')} options={[{ value: '', label: 'Any contact' }, { value: 'email', label: 'Has an email address' }, { value: 'form', label: 'Contact form only' }, { value: 'problem', label: 'Needs a new address' }, { value: 'unconfirmed', label: 'Address not confirmed' }, { value: 'none', label: 'No contact yet' }]} />
            </FilterBar>
            <div className="between-row">
                <div className="inline-actions" role="group" aria-label="Lead view">
                    <Button icon={List} variant={view === 'table' ? 'primary' : 'secondary'} aria-pressed={view === 'table'} onClick={() => setView('table')}>Table</Button>
                    <Button icon={KanbanSquare} variant={view === 'board' ? 'primary' : 'secondary'} aria-pressed={view === 'board'} onClick={() => setView('board')}>Board</Button>
                </div>
                <div className="inline-actions">
                    {can('sales.leads.import') && view === 'table' ? <Button icon={Download} variant="secondary" href={leadsFile(workspaceSlug, list.filters)}>Download as CSV</Button> : null}
                    {can('sales.leads.import') ? <Button icon={FileUp} variant="secondary" onClick={() => setModal('import')}>Import a list</Button> : null}
                    {can('sales.leads.create') ? <Button icon={Plus} variant="accent" onClick={() => setModal('create')}>Add lead</Button> : null}
                </div>
            </div>
            {view === 'table' ? (
                <>
                    {list.error ? <ErrorState title="Could not load leads" copy={list.error} /> : null}
                    {list.loading ? <LoadingState label="Loading leads" /> : list.rows.length ? (
                        <>
                            <Table
                                wide
                                highlightKey={list.highlightKey}
                                rowKey={(lead) => lead.id}
                                rows={list.rows}
                                columns={[
                                    { key: 'company', label: 'Company', render: (lead) => <><button className="client-link link-button" type="button" onClick={() => setOpenId(lead.id)}>{lead.company}</button><span className="cell-sub">{[lead.website, [lead.city, lead.country].filter(Boolean).join(', ')].filter(Boolean).join(' · ')}</span></> },
                                    { key: 'type', label: 'Type', render: (lead) => <>{lead.type || 'No type'}{lead.tier ? ` · Tier ${lead.tier}` : ''}<span className="cell-sub">{[lead.industry, lead.monthly_value && `${formatMoney(lead.monthly_value, 'AUD', 0)} a month`].filter(Boolean).join(' · ')}</span></> },
                                    { key: 'contact', label: 'Contact', cellClassName: 'cell-break', render: (lead) => <>{lead.email_problem ? <Badge status="error">{lead.email_problem === 'hard' ? 'Needs a new address' : 'Came back once'}</Badge> : null}{lead.email_unconfirmed ? <Badge status="warning">Address not confirmed</Badge> : null}{lead.contact_name || (lead.email ? null : 'No name')}<span className="cell-sub">{lead.email || (lead.contact_form_url ? <a className="link" href={lead.contact_form_url} target="_blank" rel="noopener noreferrer">Contact form</a> : 'No contact yet')}</span></> },
                                    { key: 'semrush', label: 'Search', render: (lead) => (lead.organic_traffic === null && lead.organic_keywords === null && lead.keyword_gap === null ? <span className="table-muted">No figures</span> : <>{lead.organic_traffic === null ? 'Visits unknown' : `${formatNumber(lead.organic_traffic)} visits`}<span className="cell-sub">{[lead.organic_keywords !== null && `${formatNumber(lead.organic_keywords)} keywords`, lead.keyword_gap !== null && `${formatNumber(lead.keyword_gap)} missing`].filter(Boolean).join(' · ')}</span></>) },
                                    { key: 'proposal', label: 'Proposal', render: (lead) => (lead.has_proposal ? <>{lead.proposal_url ? <a className="link" href={lead.proposal_url} target="_blank" rel="noopener noreferrer">Open page</a> : 'Private'}<span className="cell-sub">{formatNumber(lead.views)} {lead.views === 1 ? 'view' : 'views'}</span></> : <span className="table-muted">None</span>) },
                                    { key: 'status', label: 'Status', render: (lead) => <><Badge status={lead.status}>{lead.status_label}</Badge><span className="cell-sub">{formatNumber(lead.messages_count)} {lead.messages_count === 1 ? 'message' : 'messages'}</span></> },
                                    { key: 'last_contact_at', label: 'Last contact', render: (lead) => <>{formatDate(lead.last_contact_at, 'Never')}<span className="cell-sub">{lead.owner || 'Unassigned'}</span></> },
                                ]}
                            />
                            <Pagination meta={list.meta} onPageChange={list.setPage} />
                        </>
                    ) : <EmptyState icon={Users} title="No leads found" copy="Add a lead, import a list or change the filters." />}
                </>
            ) : (
                <Resource resource={board} label="Loading board">
                    {(columns) => (
                        <>
                        <p className="muted text-sm">Queued and lost leads are in the table.</p>
                        <div className="board">
                            {columns.map((column) => (
                                <section className="board-column" key={column.status} aria-label={column.label}>
                                    <h3>{column.label}<span className="count-pill">{column.total}</span></h3>
                                    {column.leads.map((lead) => (
                                        <button className="board-card" type="button" key={lead.id} onClick={() => setOpenId(lead.id)}>
                                            <strong>{lead.company}</strong>
                                            <span>{[lead.type || 'No type', lead.country, lead.monthly_value && formatMoney(lead.monthly_value, 'AUD', 0)].filter(Boolean).join(' · ')}</span>
                                            {column.status !== lead.status ? <span>{lead.status_label}</span> : null}
                                            {lead.views ? <span>Proposal opened {lead.views} {lead.views === 1 ? 'time' : 'times'}</span> : null}
                                        </button>
                                    ))}
                                    {column.total > column.leads.length ? <p className="muted text-sm">Showing the latest {column.leads.length}. Use the table for the rest.</p> : null}
                                </section>
                            ))}
                        </div>
                        </>
                    )}
                </Resource>
            )}
            {openId ? <LeadDrawer id={openId} choices={choices} onClose={() => setOpenId(null)} onChanged={reload} onDeleted={() => { setOpenId(null); reload(); notify('Lead deleted.'); }} /> : null}
            {modal === 'create' ? (
                <FormModal
                    title="Add lead"
                    wide
                    fields={[checks.reason, ...leadFields({}, choices)]}
                    before={checks.notice}
                    submitLabel="Add lead"
                    onClose={closeCreate}
                    onSubmit={async (values) => {
                        const response = await checks.guard(() => createLead(workspaceSlug, values));
                        closeCreate();
                        notify('Lead added.');
                        reload();
                        list.highlight(response.data.id);
                    }}
                />
            ) : null}
            {modal === 'import' ? <LeadImportModal choices={choices} onClose={() => setModal(null)} onImported={() => { reload(); onChoicesChanged(); }} /> : null}
        </div>
    );
}
