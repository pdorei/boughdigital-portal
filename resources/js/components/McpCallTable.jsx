import React from 'react';
import Select from '@/components/forms/Select';
import Badge from '@/components/ui/Badge';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePaginatedList } from '@/hooks/usePaginatedList';

const RESULTS = { ok: ['done', 'Done'], refused: ['pending', 'Refused'], failed: ['failed', 'Failed'] };
const OPTIONS = [{ value: '', label: 'Every result' }, ...Object.entries(RESULTS).map(([value, [, label]]) => ({ value, label }))];

/** What Claude did with a token: the tool, for whom and how it ended. Only record IDs are kept, never text. */
export default function McpCallTable({ fetcher, showPerson = false, showWorkspace = false }) {
    const { formatDateTime } = useDateFormatter();
    const list = usePaginatedList(fetcher, { initialFilters: { result: '' } });
    const records = (row) => Object.entries(row.records).map(([name, id]) => `${name.replace(/_id$/, '').replaceAll('_', ' ')} ${id}`).join(', ');

    if (list.error) return <ErrorState title="Could not load the calls" copy={list.error} />;
    if (list.loading) return <LoadingState label="Loading calls" />;

    return (
        <div className="form-stack">
            <Select label="Result" value={list.filters.result} onChange={(event) => list.setFilter('result', event.target.value)} options={OPTIONS} />
            {list.rows.length ? (
                <Table rows={list.rows} rowKey={(row) => row.id} columns={[
                    { key: 'tool', label: 'Tool', render: (row) => <><strong>{row.tool}</strong><span className="cell-sub">{records(row)}</span></> },
                    { key: 'who', label: showPerson ? 'Person and token' : 'Token', render: (row) => <>{showPerson ? row.person : row.token}{showPerson ? <span className="cell-sub">{row.token}</span> : null}{showWorkspace ? <span className="cell-sub">{row.workspace}</span> : null}</> },
                    { key: 'result', label: 'Result', render: (row) => <><Badge status={RESULTS[row.result][0]}>{RESULTS[row.result][1]}</Badge><span className="cell-sub">{row.duration_ms} ms</span></> },
                    { key: 'at', label: 'Time', render: (row) => formatDateTime(row.at) },
                ]} />
            ) : <p className="muted">No calls yet.</p>}
            <Pagination meta={list.meta} onPageChange={list.setPage} />
        </div>
    );
}
