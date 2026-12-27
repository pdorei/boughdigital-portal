import React from 'react';
import { BarChart3 } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import EmptyState from '@/components/ui/EmptyState';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { formatNumber } from '@/utils/formatNumber';

const FIGURES = [['traffic', 'Estimated visits a month'], ['keywords', 'Ranking keywords'], ['authority', 'Authority score'], ['backlinks', 'Links'], ['referring_domains', 'Linking websites']];

function Figure({ value, change }) {
    if (value === null) return <span className="table-muted">—</span>;

    return (
        <>
            {formatNumber(value)}
            {change.percent === null ? null : (
                <span className="cell-sub">
                    {change.marked ? <Badge status={change.percent > 0 ? 'active' : 'overdue'}>{change.percent > 0 ? 'Up' : 'Down'} {Math.abs(change.percent)}%</Badge> : `${change.percent > 0 ? '+' : ''}${change.percent}%`}
                </span>
            )}
        </>
    );
}

/** The client beside its competitors, this month and against the month before. Staff only. */
export default function DomainComparison({ data }) {
    const { formatDate } = useDateFormatter();

    return (
        <>
            {data.problem ? <div className="notice notice-warning">{data.problem}</div> : null}
            {data.domains.length ? (
                <>
                    <p className="muted">Figures from Semrush, read once a month. They are estimates. A change of {data.mark_percent}% or more in a month is marked.</p>
                    <Table wide rows={data.domains} rowKey={(row) => row.domain} columns={[
                        { key: 'domain', label: 'Website', render: (row) => <><strong className="break-all">{row.domain}</strong><span className="cell-sub">{row.is_client ? 'This client' : 'Competitor'}, read for {formatDate(row.month)}</span></> },
                        ...FIGURES.map(([key, label]) => ({ key, label, render: (row) => <Figure value={row[key]} change={row.changes[key]} /> })),
                        { key: 'branded_share', label: 'Visits from brand searches', render: (row) => (row.branded_share === null ? <span className="table-muted">—</span> : `${row.branded_share}%`) },
                    ]} />
                </>
            ) : <EmptyState icon={BarChart3} title="No monthly figures yet" copy="They appear after Semrush is connected and the client has a website. Competitors come from the client's record." />}
        </>
    );
}
