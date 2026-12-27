import React, { useState } from 'react';
import { ExternalLink, FileText, Presentation } from 'lucide-react';
import { getLibrary, setProposalExample } from '@/api/delivery';
import FormModal from '@/components/forms/FormModal';
import SearchInput from '@/components/forms/SearchInput';
import Select from '@/components/forms/Select';
import EmptyState from '@/components/ui/EmptyState';
import Pagination from '@/components/ui/Pagination';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { useWorkspace } from '@/hooks/useWorkspace';

const SCORES = [{ value: '', label: 'Any score' }, ...[90, 80, 70, 60].map((score) => ({ value: score, label: `${score} or more` }))];
const NONE = { industries: [], writers: [], proposals: [] };

/** Scored pieces over all clients somebody may open: good examples, and who wrote them. */
export default function Library({ base }) {
    const { workspaceSlug } = useWorkspace();
    const { feedback, notify } = useAction();
    const [choices, setChoices] = useState(NONE);
    const [using, setUsing] = useState(null);
    const list = usePaginatedList((params) => getLibrary(workspaceSlug, params).then((response) => { setChoices(response.choices); return response; }), { initialFilters: { search: '', industry: '', score: '', writer_id: '', published: '' }, perPage: 25 });
    const filter = (values) => {
        list.setFilters((current) => ({ ...current, ...values }));
        list.setPage(1);
    };
    const open = (piece, use) => setUsing({ piece, use, options: choices.proposals.filter((proposal) => proposal.pieces.includes(piece.id) !== use) });

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="filter-bar">
                <SearchInput value={list.filters.search} onChange={(search) => filter({ search })} placeholder="Search title, keyword or topic" />
                <Select label="Industry" value={list.filters.industry} onChange={(event) => filter({ industry: event.target.value })} options={[{ value: '', label: 'Any industry' }, ...choices.industries.map((industry) => ({ value: industry, label: industry }))]} />
                <Select label="Score" value={list.filters.score} onChange={(event) => filter({ score: event.target.value })} options={SCORES} />
                <Select label="Writer" value={list.filters.writer_id} onChange={(event) => filter({ writer_id: event.target.value })} options={[{ value: '', label: 'Any writer' }, ...choices.writers]} />
                <Select label="Live" value={list.filters.published} onChange={(event) => filter({ published: event.target.value })} options={[{ value: '', label: 'Live or not' }, { value: '1', label: 'Live only' }]} />
            </div>
            <Resource resource={{ data: list.meta ? list.rows : null, loading: list.loading, error: list.error }} label="Loading scored work">
                {(rows) => (rows.length ? (
                    <Table wide rows={rows} rowKey={(row) => row.id} columns={[
                        { key: 'title', label: 'Piece', render: (row) => <><a className="client-link" href={`${base}/editor/${row.id}`}>{row.title}</a><span className="cell-sub">{[row.type, row.topic || row.keyword].filter(Boolean).join(' · ')}</span></> },
                        { key: 'client', label: 'Client', render: (row) => <>{row.client.name}{row.client.industry ? <span className="cell-sub">{row.client.industry}</span> : null}</> },
                        { key: 'writer', label: 'Writer', render: (row) => row.writer || <span className="table-muted">No writer</span> },
                        { key: 'score', label: 'Score', render: (row) => <>{row.score} of 100<span className="cell-sub">{row.by_leader ? 'Team Leader' : 'AI check only'}</span></> },
                        { key: 'actions', label: 'Actions', render: (row) => (row.url ? (
                            <RowActions label={`Open actions for ${row.title}`} actions={[
                                { label: 'Open live page', icon: ExternalLink, onClick: () => window.open(row.url, '_blank', 'noopener,noreferrer') },
                                ...(choices.proposals.some((proposal) => !proposal.pieces.includes(row.id)) ? [{ label: 'Show in a proposal', icon: Presentation, onClick: () => open(row, true) }] : []),
                                ...(choices.proposals.some((proposal) => proposal.pieces.includes(row.id)) ? [{ label: 'Take off a proposal', icon: Presentation, onClick: () => open(row, false) }] : []),
                            ]} />
                        ) : null) },
                    ]} />
                ) : <EmptyState icon={FileText} title="No scored work found" copy="Pieces appear here once they have a score. Change the filters to see more." />)}
            </Resource>
            <Pagination meta={list.meta} onPageChange={list.setPage} />
            {using ? (
                <FormModal
                    title={using.use ? 'Show in a proposal' : 'Take off a proposal'}
                    description={using.use ? 'The proposal page gets only the title and the link to the live page. Check first that the client is happy to be an example.' : 'The title and link disappear from the proposal page.'}
                    fields={[{ name: 'proposal', label: 'Proposal for', type: 'select', value: using.options[0].value, options: using.options }]}
                    submitLabel={using.use ? 'Show piece' : 'Take off'}
                    onClose={() => setUsing(null)}
                    onSubmit={async ({ proposal }) => {
                        await setProposalExample(workspaceSlug, using.piece.id, proposal, using.use);
                        setUsing(null);
                        notify(using.use ? 'The piece is on the proposal page.' : 'The piece is off the proposal page.');
                        list.reload();
                    }}
                />
            ) : null}
        </div>
    );
}
