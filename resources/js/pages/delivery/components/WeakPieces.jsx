import React from 'react';
import { TrendingUp } from 'lucide-react';
import { getWeakPieces } from '@/api/delivery';
import EmptyState from '@/components/ui/EmptyState';
import MoreTable from '@/components/ui/MoreTable';
import Resource from '@/components/ui/Resource';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';

/** Published pieces few people see, with what the figures say about it, and what to write next. */
export default function WeakPieces({ base }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const resource = useResource(() => getWeakPieces(workspaceSlug));

    return (
        <Resource resource={resource} label="Loading weak pieces">
            {({ rows, days, views, not_measured: unknown, next }) => (
                <div className="form-stack">
                    <p className="muted">Live for more than {formatNumber(days)} days with fewer than {formatNumber(views)} views. A Super Admin can change both figures.{unknown ? ` ${formatNumber(unknown)} older ${unknown === 1 ? 'piece is' : 'pieces are'} left out, because Google Analytics has not measured the views of that client long enough.` : ''}</p>
                    {rows.length ? (
                        <MoreTable wide rows={rows} rowKey={(row) => row.id} columns={[
                            { key: 'title', label: 'Piece', render: (row) => <><a className="client-link" href={`${base}/editor/${row.id}`}>{row.title}</a><span className="cell-sub">{row.client.name}{row.writer ? ` · ${row.writer}` : ''}</span></> },
                            { key: 'published_at', label: 'Live since', cellClassName: 'cell-nowrap', render: (row) => formatDate(row.published_at) },
                            { key: 'views', label: 'Views', render: (row) => <>{formatNumber(row.views)}{row.counted_from > row.published_at ? <span className="cell-sub">counted from {formatDate(row.counted_from)}</span> : null}</> },
                            { key: 'reasons', label: 'What to do', render: (row) => <ul className="plain-list">{row.reasons.map((reason) => <li key={reason.why}>{reason.why} {reason.do}</li>)}</ul> },
                        ]} />
                    ) : <EmptyState icon={TrendingUp} title="No weak pieces" copy="Every measured piece has enough views, or none has been live long enough." />}
                    {next.length ? (
                        <section className="form-stack">
                            <h3 className="card-title">What to write next</h3>
                            {next.map(({ client, keywords }) => (
                                <div key={client.id}>
                                    <strong>{client.name}</strong>
                                    <ul className="list">{keywords.map((row) => <li className="list-row" key={row.keyword}><span>{row.keyword}<span className="cell-sub">{row.why}</span></span><span className="muted">{row.volume === null ? 'Searches not known' : `${formatNumber(row.volume)} searches a month`}</span></li>)}</ul>
                                </div>
                            ))}
                        </section>
                    ) : null}
                </div>
            )}
        </Resource>
    );
}
