import React from 'react';
import { Award, Clock, FileCheck2, GraduationCap, Star, Type } from 'lucide-react';
import BarList from '@/components/charts/BarList';
import ColumnChart from '@/components/charts/ColumnChart';
import EmptyState from '@/components/ui/EmptyState';
import StatsGrid from '@/components/ui/StatsGrid';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { formatMonthYear } from '@/utils/date';
import { formatNumber } from '@/utils/formatNumber';

const score = (value) => value ?? '—';
const figure = (value) => (value === null || value === undefined ? '—' : formatNumber(value));
const signed = (value) => (value === null ? '—' : value > 0 ? `+${value}` : String(value));
const monthName = (month) => formatMonthYear(`${month}-01`);

/** Scores and feedback of one writer. The writer sees the same as their Team Leader. */
export default function WriterFeedback({ writer, base }) {
    const { formatDate } = useDateFormatter();
    const scored = writer.months.some((month) => month.ai !== null || month.team_leader !== null);
    const piece = (row) => <a className="client-link" href={`${base}/editor/${row.id}`}>{row.title}</a>;

    return (
        <div className="page-stack">
            <StatsGrid stats={[
                { label: 'Approved pieces', value: writer.pieces, trend: 'Last 90 days', icon: FileCheck2, variant: 'emerald' },
                { label: 'Words', value: formatNumber(writer.words), trend: 'Last 90 days', icon: Type, variant: 'blue' },
                { label: 'Average score', value: writer.score ?? 'No scores', trend: writer.tier || 'Scored by a Team Leader', icon: Star, variant: 'orange' },
                { label: 'On time', value: writer.on_time === null ? 'No data' : `${writer.on_time}%`, trend: 'Submitted by the due date', icon: Clock, variant: 'violet' },
            ]} />
            {writer.awards?.length ? <p><Award size={16} aria-hidden="true" /> Writer of the month: {writer.awards.map(monthName).join(', ')}</p> : null}
            {writer.categories ? (
                <div className="grid-two divided">
                    <section><h3 className="card-title">Average by area, of 20</h3><BarList max={20} rows={writer.categories} /></section>
                    <section>
                        <h3 className="card-title">Areas to improve</h3>
                        {writer.improve.length ? (
                            <ul className="list">{writer.improve.map((area) => <li className="list-row" key={area.key}><span><strong>{area.label}, {area.value} of 20</strong><span className="cell-sub">{area.advice}</span></span></li>)}</ul>
                        ) : <p className="muted">Every area averages 16 or more.</p>}
                        {writer.suggested_training.length ? (
                            <>
                                <h3 className="card-title">Suggested training</h3>
                                <ul className="list">{writer.suggested_training.map((module) => <li className="list-row" key={module.id}><a className="client-link" href={`${base}/training`}><GraduationCap size={15} aria-hidden="true" /> {module.title}</a></li>)}</ul>
                            </>
                        ) : null}
                    </section>
                </div>
            ) : null}
            <section>
                <h3 className="card-title">Month by month</h3>
                {scored ? <ColumnChart label="Average score by month" series={['Team Leader', 'AI']} rows={writer.months.map((month) => ({ label: monthName(month.month), values: [month.team_leader, month.ai] }))} /> : <p className="muted">The chart starts with the first score.</p>}
                <Table rows={[...writer.months].reverse()} rowKey={(month) => month.month} columns={[
                    { key: 'month', label: 'Month', render: (month) => monthName(month.month) },
                    { key: 'team_leader', label: 'Team Leader', render: (month) => score(month.team_leader) },
                    { key: 'ai', label: 'AI', render: (month) => score(month.ai) },
                    { key: 'pieces', label: 'Approved pieces', render: (month) => month.pieces },
                    { key: 'words', label: 'Words', render: (month) => formatNumber(month.words) },
                ]} />
            </section>
            {writer.recent.length ? (
                <section>
                    <h3 className="card-title">Latest scores</h3>
                    <Table rows={writer.recent} rowKey={(row) => row.id} columns={[
                        { key: 'title', label: 'Piece', render: (row) => <>{piece(row)}<span className="cell-sub">{row.client}</span></> },
                        { key: 'team_leader', label: 'Team Leader', render: (row) => score(row.team_leader) },
                        { key: 'ai', label: 'AI', render: (row) => score(row.ai) },
                        { key: 'difference', label: 'Difference', render: (row) => signed(row.difference) },
                        { key: 'date', label: 'Scored', cellClassName: 'cell-nowrap', render: (row) => formatDate(row.date) },
                    ]} />
                    <p className="muted text-sm">The Team Leader score counts. The AI score is a first check.</p>
                </section>
            ) : <EmptyState icon={Star} title="No scores yet" copy="Scores and notes appear after a piece is checked." />}
            {writer.performance.length ? (
                <section>
                    <h3 className="card-title">How live pieces perform</h3>
                    <Table rows={writer.performance} rowKey={(row) => row.id} columns={[
                        { key: 'title', label: 'Piece', render: (row) => <>{piece(row)}<span className="cell-sub">{[row.type, `Live since ${formatDate(row.live)}`].filter(Boolean).join(' · ')}</span></> },
                        { key: 'keywords', label: 'Keywords ranked', render: (row) => figure(row.keywords) },
                        { key: 'clicks', label: 'Clicks', render: (row) => figure(row.clicks) },
                        { key: 'best_position', label: 'Best position', render: (row) => figure(row.best_position) },
                        { key: 'enquiries', label: 'Enquiries', render: (row) => figure(row.enquiries) },
                    ]} />
                    <p className="muted text-sm">From Semrush, Search Console and Google Analytics of the client. A dash means there is no figure yet.</p>
                </section>
            ) : null}
            {writer.timeline.length ? (
                <section>
                    <h3 className="card-title">Feedback timeline</h3>
                    <ol className="list">
                        {writer.timeline.map((note) => (
                            <li className="list-row" key={note.key}>
                                <span>
                                    <span className="cell-sub">{[formatDate(note.at), note.by, note.score === null ? null : `Score ${note.score}`].filter(Boolean).join(' · ')}</span>
                                    {piece(note)}
                                    <span className="preserve-lines">{note.text}</span>
                                </span>
                            </li>
                        ))}
                    </ol>
                </section>
            ) : null}
        </div>
    );
}
