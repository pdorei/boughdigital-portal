import React, { useState } from 'react';
import { ExternalLink, Link2, Newspaper, Plus, RefreshCw, Trash2 } from 'lucide-react';
import { addNews, addSource, getNews, pullNews, removeNews, removeSource } from '@/api/people';
import FilterBar from '@/components/forms/FilterBar';
import FormModal from '@/components/forms/FormModal';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import RowActions from '@/components/ui/RowActions';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useClientChoices } from '@/hooks/useClientChoices';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';

const TYPES = [{ value: '', label: 'All sources' }, { value: 'google_news', label: 'Google News' }, { value: 'linkedin', label: 'LinkedIn' }, { value: 'website', label: 'Websites' }];

export default function Updates() {
    const { can } = usePermissions();
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const manages = can('people.updates.manage');
    const clients = useClientChoices(manages);
    const [sources, setSources] = useState([]);
    const [topics, setTopics] = useState([]);
    const [modal, setModal] = useState(null);
    const list = usePaginatedList((params) => getNews(workspaceSlug, params).then((response) => { setSources(response.sources); setTopics(response.topics); return response; }), { initialFilters: { type: '', tag: '' }, perPage: 25 });
    const label = (type) => TYPES.find((item) => item.value === type)?.label || 'Website';

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={workspaceName} title="Updates" description="Industry news from sources we accept. New items are added every morning." action={manages ? <div className="inline-actions"><Button icon={RefreshCw} variant="secondary" loading={busy} disabled={!sources.length} onClick={() => run(() => pullNews(workspaceSlug), 'Looking for new items. Reload the page in a minute.')}>Check now</Button><Button icon={Plus} variant="accent" onClick={() => setModal('news')} disabled={!sources.length}>Add update</Button></div> : null} />
            <div className="grid-two">
                <Card padded>
                    <div className="form-stack">
                        <FilterBar>
                            <Select label="Source" value={list.filters.type} onChange={(event) => list.setFilter('type', event.target.value)} options={TYPES} />
                            <Select label="Topic" value={list.filters.tag} onChange={(event) => list.setFilter('tag', event.target.value)} options={[{ value: '', label: 'All topics' }, ...[...new Set([...topics, list.filters.tag].filter(Boolean))].map((topic) => ({ value: topic, label: topic }))]} />
                        </FilterBar>
                        {list.error ? <ErrorState title="Could not load updates" copy={list.error} /> : null}
                        {list.loading ? <LoadingState label="Loading updates" /> : list.rows.length ? (
                            <>
                                <ul className="list">
                                    {list.rows.map((item) => (
                                        <li className="list-row" key={item.id}>
                                            <span>
                                                <a className="client-link" href={item.url} target="_blank" rel="noopener noreferrer">{item.title} <ExternalLink size={14} aria-hidden="true" /></a>
                                                {item.summary ? <span className="cell-sub">{item.summary}</span> : null}
                                                <span className="cell-sub">{[item.site || label(item.source), item.summary_by === 'claude' ? 'Summary by Claude' : null, item.client, formatDate(item.published_at)].filter(Boolean).join(' · ')}</span>
                                                {item.tags.length ? <span className="tag-list">{item.tags.map((tag) => <button className="tag-chip tag-chip-static" type="button" key={tag} onClick={() => list.setFilter('tag', tag)}>{tag}</button>)}</span> : null}
                                            </span>
                                            {manages ? <RowActions label={`Open actions for ${item.title}`} actions={[{ label: 'Remove', icon: Trash2, variant: 'danger', confirm: { title: 'Remove this update?', description: 'It leaves the list for everyone and is not added again.', confirmLabel: 'Remove update' }, onClick: async () => { if (await run(() => removeNews(workspaceSlug, item.id), 'Update removed.')) list.reload(); } }]} /> : null}
                                        </li>
                                    ))}
                                </ul>
                                <Pagination meta={list.meta} onPageChange={list.setPage} />
                            </>
                        ) : <EmptyState icon={Newspaper} title="No updates yet" copy={manages ? 'Add an accepted source, then add updates from it.' : 'Updates appear here when they are added.'} />}
                    </div>
                </Card>
                {manages ? (
                    <Card title="Accepted sources" action={<Button icon={Plus} variant="secondary" onClick={() => setModal('source')}>Add</Button>} padded>
                        <ul className="list">
                            {sources.map((source) => <li className="list-row list-row-center" key={source.id}><span className="break-all">{source.url}<span className="cell-sub"><Badge>{label(source.type)}</Badge></span>{source.type === 'linkedin' ? <span className="cell-sub">{source.last_item_at ? `Last post added ${formatDate(source.last_item_at)}` : 'No post added yet'}. LinkedIn has no feed, so posts are pasted here.</span> : source.last_error ? <span className="cell-sub text-warning">{source.last_error}</span> : source.checked_at ? <span className="cell-sub">Checked {formatDate(source.checked_at)}</span> : null}</span><RowActions label={`Open actions for ${source.url}`} actions={[{ label: 'Open', icon: ExternalLink, href: source.url, external: true }, { label: 'Add update', icon: Plus, onClick: () => setModal('news') }, { label: 'Remove', icon: Trash2, variant: 'danger', confirm: { title: 'Remove this source?', description: 'It is no longer read, and new updates from it are refused. Updates you already have stay.', confirmLabel: 'Remove source' }, onClick: async () => { if (await run(() => removeSource(workspaceSlug, source.id), 'Source removed.')) list.reload(); } }]} /></li>)}
                        </ul>
                        {!sources.length ? <p className="muted">No sources yet.</p> : null}
                    </Card>
                ) : null}
            </div>
            {modal === 'source' ? <FormModal title="Add source" fields={[{ name: 'url', label: 'Address', type: 'url', icon: Link2, placeholder: 'https://', required: true }]} submitLabel="Add source" onClose={() => setModal(null)} onSubmit={async ({ url }) => { await addSource(workspaceSlug, url); setModal(null); notify('Source added.'); list.reload(); }} /> : null}
            {modal === 'news' ? (
                <FormModal
                    title="Add update"
                    fields={[
                        { name: 'title', label: 'Title', required: true },
                        { name: 'url', label: 'Link, from an accepted source', type: 'url', icon: Link2, required: true },
                        { name: 'text', label: 'Text of the post or article (optional)', type: 'textarea', rows: 5, hint: 'Paste it when there is no summary. Claude makes a short summary and topics from it when it is connected.' },
                        { name: 'summary', label: 'Summary', type: 'textarea', rows: 3 },
                        { name: 'tags', label: 'Topics, separated by commas', half: true },
                        { name: 'client_id', label: 'Only for one client', type: 'select', options: [{ value: '', label: 'Everyone' }, ...clients], half: true },
                    ]}
                    submitLabel="Add update"
                    onClose={() => setModal(null)}
                    onSubmit={async (values) => {
                        await addNews(workspaceSlug, { ...values, tags: (values.tags || '').split(',').map((tag) => tag.trim()).filter(Boolean) });
                        setModal(null);
                        notify('Update added.');
                        list.reload();
                    }}
                />
            ) : null}
        </div>
    );
}
