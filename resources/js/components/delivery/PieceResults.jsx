import React from 'react';
import DetailList from '@/components/ui/DetailList';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { formatNumber } from '@/utils/formatNumber';
import { monthName } from '@/utils/money';

const figure = (value) => (value === null || value === undefined ? 'Not measured yet' : formatNumber(value));

/** One line for tables. Nothing measured is never shown as zero. */
export function ResultsLine({ results }) {
    if (!results) return <span className="table-muted">—</span>;
    const parts = [
        results.keywords !== null && results.keywords !== undefined && `${formatNumber(results.keywords)} ${results.keywords === 1 ? 'keyword' : 'keywords'} ranked`,
        results.best_position && `best position ${results.best_position}`,
        results.clicks !== null && results.clicks !== undefined && `${formatNumber(results.clicks)} clicks`,
        results.enquiries !== null && results.enquiries !== undefined && `${formatNumber(results.enquiries)} enquiries`,
    ].filter(Boolean);

    return parts.length ? parts.join(' · ') : <span className="table-muted">Not measured yet</span>;
}

const cell = (value) => (value === null || value === undefined ? '—' : formatNumber(value));

/** One row per month. Counted by Google, never estimated. */
export function MonthlyResults({ months }) {
    if (!months?.length) return null;

    return (
        <Table wide rows={[...months].reverse()} rowKey={(row) => row.month} columns={[
            { key: 'month', label: 'Month', render: (row) => `${monthName(Number(row.month.slice(5)))} ${row.month.slice(0, 4)}` },
            ...[['views', 'Views'], ['clicks', 'Clicks'], ['impressions', 'Times shown'], ['position', 'Average position'], ['sessions', 'Visits'], ['enquiries', 'Enquiries'], ['conversions', 'On the page itself']].map(([key, label]) => ({ key, label, render: (row) => cell(row[key]) })),
        ]} />
    );
}

/** What the figures can and cannot say, in the terms of Google Analytics. */
export function MeasuringNote() {
    return <p className="muted text-sm">Enquiries come from visits that started on this page. "On the page itself" are enquiries sent from this page, wherever the visit started, so one enquiry can be in both. Google Analytics does not tell the portal which other pages somebody read before an enquiry, so help from other pages cannot be measured here.</p>;
}

/** What a live piece has brought in since it was published. */
export default function PieceResults({ results }) {
    const { formatDate } = useDateFormatter();
    if (!results) return <p className="muted">Results appear once the piece is live.</p>;

    return (
        <div className="form-stack">
            <DetailList single items={[
                { label: 'Views', value: figure(results.views) },
                { label: 'Clicks', value: figure(results.clicks) },
                { label: 'Impressions', value: figure(results.impressions) },
                { label: 'Visits', value: figure(results.sessions) },
                { label: 'Enquiries', value: figure(results.enquiries) },
                { label: 'Enquiries on the page itself', value: figure(results.conversions) },
                { label: 'Keywords ranked', value: results.top_10 ? `${figure(results.keywords)}, ${formatNumber(results.top_10)} in the top 10` : figure(results.keywords) },
                { label: 'Best position', value: figure(results.best_position) },
            ]} />
            <MonthlyResults months={results.months} />
            <MeasuringNote />
            <p className="muted text-sm">{results.since ? `Since it went live on ${formatDate(results.since)}. ` : ''}{results.updated_at ? `Figures up to ${formatDate(results.updated_at)}.` : 'The first figures arrive after Google Analytics and Search Console are connected and read.'}</p>
        </div>
    );
}
