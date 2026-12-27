import React, { useState } from 'react';
import { FileText } from 'lucide-react';
import { getPieces } from '@/api/delivery';
import SearchInput from '@/components/forms/SearchInput';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import Pagination from '@/components/ui/Pagination';
import Resource from '@/components/ui/Resource';
import Table from '@/components/ui/Table';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useLive } from '@/hooks/useLive';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';
import Library from '@/pages/delivery/components/Library';
import WeakPieces from '@/pages/delivery/components/WeakPieces';
import { formatNumber } from '@/utils/formatNumber';

const VIEWS = [{ value: 'open', label: 'Up next' }, { value: 'finished', label: 'Finished' }, { value: 'all', label: 'All pieces' }];

const ALL = 'All pieces';
const LIBRARY = 'Scored work';
const WEAK = 'Weak pieces';

/** Every piece the person may open, across clients. */
export default function Pieces({ base }) {
    const { workspaceName } = useWorkspace();
    const { can } = usePermissions();
    const [tab, setTab] = useState(ALL);
    const tabs = [ALL, ...(can('delivery.scores.view') ? [LIBRARY] : []), ...(can('reporting.performance.view') ? [WEAK] : [])];

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Pieces" description="Everything being written, checked and delivered, for all your clients." />
            <Card>
                <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Lists of pieces" />
                <TabPanel tab={tab}>
                    <div className="card-pad">{tab === LIBRARY ? <Library base={base} /> : tab === WEAK ? <WeakPieces base={base} /> : <AllPieces base={base} />}</div>
                </TabPanel>
            </Card>
        </div>
    );
}

function AllPieces({ base }) {
    const { options, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const list = usePaginatedList((params) => getPieces(workspaceSlug, params), {
        initialFilters: { view: 'open', stage: '', type: '', search: '' },
        perPage: 25,
        syncUrl: true,
    });
    const resource = { data: list.meta ? list.rows : null, loading: list.loading, error: list.error };
    const filter = (values) => {
        list.setFilters((current) => ({ ...current, ...values }));
        list.setPage(1);
    };
    useLive('delivery', list.reload);

    return (
        <div className="form-stack">
            <div className="filter-bar">
                <SearchInput value={list.filters.search} onChange={(search) => filter({ search })} placeholder="Search title or keyword" />
                <Select label="Show" value={list.filters.view} onChange={(event) => filter({ view: event.target.value, stage: '' })} options={VIEWS} />
                <Select label="Stage" value={list.filters.stage} onChange={(event) => filter({ stage: event.target.value, view: 'all' })} options={[{ value: '', label: 'Any stage' }, ...options.article_stages]} />
                <Select label="Type" value={list.filters.type} onChange={(event) => filter({ type: event.target.value })} options={[{ value: '', label: 'Any type' }, ...options.content_types]} />
            </div>
            <Resource resource={resource} label="Loading pieces">
                {(rows) => (rows.length ? (
                    <Table wide rows={rows} rowKey={(row) => row.id} columns={[
                        { key: 'title', label: 'Piece', render: (row) => <><a className="client-link" href={`${base}/editor/${row.id}`}>{row.title}</a><span className="cell-sub">{[row.type, row.keyword].filter(Boolean).join(' · ')}</span></> },
                        { key: 'client', label: 'Client', render: (row) => row.client.name },
                        { key: 'writer', label: 'Writer', render: (row) => row.writer || <span className="table-muted">No writer</span> },
                        { key: 'stage', label: 'Stage', render: (row) => <Badge status={row.stage}>{row.stage_label}</Badge> },
                        { key: 'due', label: 'Due', cellClassName: 'cell-nowrap', render: (row) => formatDate(row.due, 'Not set') },
                        { key: 'words', label: 'Words', render: (row) => <>{formatNumber(row.words || 0)}{row.target ? <span className="cell-sub">of {formatNumber(row.target)}</span> : null}</> },
                    ]} />
                ) : <EmptyState icon={FileText} title="No pieces found" copy="Change the filters, or start a piece from a client's calendar." />)}
            </Resource>
            <Pagination meta={list.meta} onPageChange={list.setPage} />
        </div>
    );
}
