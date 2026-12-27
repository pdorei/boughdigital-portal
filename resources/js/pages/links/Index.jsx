import React, { useState } from 'react';
import { ExternalLink, Eye, Link2, Pencil, Plus, Trash2 } from 'lucide-react';
import { addLink, deleteProspect, getProspects, removeLink, saveProspect } from '@/api/links';
import FilterBar from '@/components/forms/FilterBar';
import FormModal from '@/components/forms/FormModal';
import SearchInput from '@/components/forms/SearchInput';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Modal from '@/components/ui/Modal';
import Pagination from '@/components/ui/Pagination';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useClientChoices } from '@/hooks/useClientChoices';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';

const GIVEN = [{ value: '', label: 'All websites' }, { value: '1', label: 'Gave a link' }, { value: '0', label: 'No link yet' }];
const AUTHORITY = [{ value: '', label: 'Any authority' }, ...[20, 40, 60, 80].map((value) => ({ value: String(value), label: `${value} or more` }))];

function prospectFields(row = {}) {
    return [
        { name: 'website', label: 'Website, such as example.com', value: row.website, required: true, maxLength: 255 },
        { name: 'industry', label: 'Industry', value: row.industry, maxLength: 120, half: true },
        { name: 'location', label: 'Location', value: row.location, maxLength: 120, half: true },
        { name: 'authority', label: 'Domain authority (0 to 100)', type: 'number', min: 0, max: 100, value: row.authority },
        { name: 'contact_name', label: 'Contact person', value: row.contact_name, maxLength: 160, half: true },
        { name: 'contact_email', label: 'Contact email', type: 'email', value: row.contact_email, maxLength: 254, half: true },
        { name: 'notes', label: 'Notes', type: 'textarea', rows: 3, value: row.notes, maxLength: 2000 },
    ];
}

/** Websites that may link to clients, and the links obtained so far. */
export default function LinkProspects() {
    const { can } = usePermissions();
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { feedback, notify, run } = useAction();
    const may = (action) => can(`operations.competitors.${action}`);
    const clients = useClientChoices(may('create'));
    const list = usePaginatedList((params) => getProspects(workspaceSlug, params), { initialFilters: { search: '', authority_min: '', has_given_link: '' }, perPage: 25, syncUrl: true });
    const [modal, setModal] = useState(null);
    const close = () => setModal(null);
    const opened = modal?.type === 'links' ? list.rows.find((row) => row.id === modal.row.id) : null;
    const filtered = Object.values(list.filters).some(Boolean);

    async function saved(message) {
        close();
        notify(message);
        list.reload();
    }

    const actions = (row) => [
        { label: 'View links', icon: Eye, onClick: () => setModal({ type: 'links', row }) },
        may('create') ? { label: 'Record a link', icon: Link2, onClick: () => setModal({ type: 'record', row }) } : null,
        may('update') ? { label: 'Edit', icon: Pencil, onClick: () => setModal({ type: 'edit', row }) } : null,
        may('delete') && !row.links.length ? {
            label: 'Delete', icon: Trash2, variant: 'danger',
            confirm: { title: `Delete ${row.website}?`, description: 'The website is removed from the list.', confirmLabel: 'Delete' },
            onClick: async () => { if (await run(() => deleteProspect(workspaceSlug, row.id), 'Website deleted.')) list.reload(); },
        } : null,
    ].filter(Boolean);

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={workspaceName} title="Link prospects" description="Websites that may link to our clients, and the links obtained so far." action={may('create') ? <Button icon={Plus} variant="accent" onClick={() => setModal({ type: 'add' })}>Add website</Button> : null} />
            <Card padded>
                <div className="form-stack">
                    <FilterBar>
                        <SearchInput value={list.filters.search} onChange={(value) => list.setFilter('search', value)} placeholder="Search website, industry or location" />
                        <Select label="Authority" value={list.filters.authority_min} onChange={(event) => list.setFilter('authority_min', event.target.value)} options={AUTHORITY} />
                        <Select label="Links" value={list.filters.has_given_link} onChange={(event) => list.setFilter('has_given_link', event.target.value)} options={GIVEN} />
                    </FilterBar>
                    {list.error ? <ErrorState title="Could not load the list" copy={list.error} /> : null}
                    {list.loading ? <LoadingState label="Loading websites" /> : list.rows.length ? (
                        <>
                            <Table rows={list.rows} rowKey={(row) => row.id} columns={[
                                { key: 'website', label: 'Website', cellClassName: 'cell-break', render: (row) => <>{row.website}{row.contact_name || row.contact_email ? <span className="cell-sub">{[row.contact_name, row.contact_email].filter(Boolean).join(' · ')}</span> : null}</> },
                                { key: 'industry', label: 'Industry', render: (row) => row.industry || '—' },
                                { key: 'authority', label: 'Authority', render: (row) => row.authority ?? '—' },
                                { key: 'location', label: 'Location', render: (row) => row.location || '—' },
                                { key: 'links', label: 'Links', render: (row) => (row.links.length ? <>{row.links.length}<span className="cell-sub">{[...new Set(row.links.map((link) => link.client.name))].join(', ')}</span></> : 'None yet') },
                                { key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.website}`} actions={actions(row)} /> },
                            ]} />
                            <Pagination meta={list.meta} onPageChange={list.setPage} />
                        </>
                    ) : <EmptyState icon={Link2} title={filtered ? 'No website matches' : 'No websites yet'} copy={filtered ? 'Change the filters to see more.' : 'Add a website that may link to a client.'} />}
                </div>
            </Card>
            {modal?.type === 'add' ? <FormModal title="Add website" fields={prospectFields()} submitLabel="Add website" onClose={close} onSubmit={async (values) => { await saveProspect(workspaceSlug, values); await saved('Website added.'); }} /> : null}
            {modal?.type === 'edit' ? <FormModal title={`Edit ${modal.row.website}`} fields={prospectFields(modal.row)} onClose={close} onSubmit={async (values) => { await saveProspect(workspaceSlug, values, modal.row.id); await saved('Website saved.'); }} /> : null}
            {modal?.type === 'record' ? (
                <FormModal
                    title={`Record a link from ${modal.row.website}`}
                    fields={[
                        { name: 'client_id', label: 'Client', type: 'select', options: [{ value: '', label: 'Choose a client' }, ...clients] },
                        { name: 'link_url', label: 'Page with the link', type: 'url', required: true, maxLength: 2048 },
                        { name: 'target_url', label: 'Page of the client it links to', type: 'url', maxLength: 2048 },
                        { name: 'link_type', label: 'Type, such as guest post or directory', required: true, maxLength: 60, half: true },
                        { name: 'obtained_on', label: 'Date (today when empty)', type: 'date', half: true },
                        { name: 'notes', label: 'Notes', type: 'textarea', rows: 3, maxLength: 2000 },
                    ]}
                    submitLabel="Record link"
                    onClose={close}
                    onSubmit={async (values) => { await addLink(workspaceSlug, modal.row.id, values); await saved('Link recorded.'); }}
                />
            ) : null}
            {opened ? (
                <Modal title={`Links from ${opened.website}`} description="Links for clients you can open." onClose={close} wide>
                    {opened.notes ? <p>{opened.notes}</p> : null}
                    {opened.links.length ? (
                        <ul className="list">
                            {opened.links.map((link) => (
                                <li className="list-row" key={link.id}>
                                    <span className="cell-break">
                                        <a className="client-link" href={link.link_url} target="_blank" rel="noopener noreferrer">{link.link_url} <ExternalLink size={14} aria-hidden="true" /></a>
                                        <span className="cell-sub">{[link.client.name, link.link_type, formatDate(link.obtained_on)].join(' · ')}</span>
                                        {link.target_url ? <span className="cell-sub">Links to {link.target_url}</span> : null}
                                        {link.notes ? <span className="cell-sub">{link.notes}</span> : null}
                                    </span>
                                    {may('delete') ? <RowActions label={`Open actions for the link of ${link.client.name}`} actions={[{
                                        label: 'Delete', icon: Trash2, variant: 'danger',
                                        confirm: { title: 'Delete this link?', description: 'The record is removed. The website stays in the list.', confirmLabel: 'Delete' },
                                        onClick: async () => { if (await run(() => removeLink(workspaceSlug, opened.id, link.id), 'Link deleted.')) list.reload(); },
                                    }]} /> : null}
                                </li>
                            ))}
                        </ul>
                    ) : <EmptyState icon={Link2} title="No links yet" copy="Record a link when this website gives one." />}
                </Modal>
            ) : null}
        </div>
    );
}
