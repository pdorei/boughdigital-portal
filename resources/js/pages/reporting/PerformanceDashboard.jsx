import React, { useState } from 'react';
import { BarChart3, KeyRound, LineChart, ListOrdered, Medal, Plus, Trash2, Trophy } from 'lucide-react';
import BarList from '@/components/charts/BarList';
import ColumnChart from '@/components/charts/ColumnChart';
import PositionChart from '@/components/charts/PositionChart';
import { MeasuringNote, MonthlyResults } from '@/components/delivery/PieceResults';
import Checkbox from '@/components/forms/Checkbox';
import Input from '@/components/forms/Input';
import SearchInput from '@/components/forms/SearchInput';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import Modal from '@/components/ui/Modal';
import MoreTable from '@/components/ui/MoreTable';
import RowActions from '@/components/ui/RowActions';
import StatsGrid from '@/components/ui/StatsGrid';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { formatNumber } from '@/utils/formatNumber';
import { monthName } from '@/utils/money';
import { labelize } from '@/utils/text';
import DomainComparison from '@/pages/reporting/DomainComparison';
import ContentReturn from '@/pages/reporting/ContentReturn';
import GapAnalysis from '@/pages/reporting/GapAnalysis';

const TABS = ['Overview', 'Content performance', 'Intent and brand', 'Positions', 'Pages', 'Quick wins', 'Gap analysis', 'Keyword tracker'];

const SOURCES = { connected: ['active', 'Connected'], error: ['overdue', 'Has a problem'], missing: ['default', 'Not connected'] };
const number = (value) => (value === null || value === undefined ? '—' : formatNumber(value));
const share = (value) => (value === null || value === undefined ? '—' : `${value}%`);

/** Which services the figures come from, and when each one last answered. */
function Sources({ sources, problem }) {
    const { formatDateTime } = useDateFormatter();

    return (
        <section>
            <h3 className="card-title">Where the figures come from</h3>
            <ul className="list">{sources.map((source) => <li className="list-row" key={source.key}><span><strong>{source.label}</strong><span className="cell-sub">{source.at ? `Last read ${formatDateTime(source.at)}` : 'Not read yet'}{source.key === 'semrush' && problem ? `. ${problem}` : ''}</span></span><Badge status={SOURCES[source.state][0]}>{SOURCES[source.state][1]}</Badge></li>)}</ul>
        </section>
    );
}

function Traffic({ months }) {
    const rows = (keys) => months.map((row) => ({ label: monthName(Number(row.month.slice(5))), values: keys.map((key) => row[key]) }));
    const charts = [['Visits and clicks from search', ['visits', 'clicks'], ['Visits', 'Clicks from search']], ['Enquiries', ['enquiries'], ['Enquiries']], ['Estimated visits from search, by Semrush', ['estimated_traffic'], ['Estimated visits a month']]]
        .filter(([, keys]) => months.some((row) => keys.some((key) => row[key] !== null)));

    return charts.map(([title, keys, series]) => <section key={title}><h3 className="card-title">{title}</h3><ColumnChart label={`${title}, last twelve months`} series={series} rows={rows(keys)} format={formatNumber} /></section>);
}

function Change({ value }) {
    if (value === null) return <span className="table-muted">—</span>;
    if (value === 0) return 'No change';

    return <span className={value > 0 ? 'change-up' : 'change-down'}>{value > 0 ? `Up ${value}` : `Down ${Math.abs(value)}`}</span>;
}

const COLUMNS = [
    { key: 'keyword', label: 'Keyword', render: (row) => <><strong>{row.keyword}</strong>{row.url ? <span className="cell-sub break-all">{row.url}</span> : null}</> },
    { key: 'position', label: 'Position', render: (row) => (row.position ?? <span className="table-muted">{row.measured ? 'Not in top 100' : 'Not measured'}</span>) },
    { key: 'change', label: 'Change', render: (row) => <Change value={row.change} /> },
    { key: 'volume', label: 'Searches a month', render: (row) => (row.volume === null ? '—' : formatNumber(row.volume)) },
    { key: 'cpc', label: 'Cost per click', render: (row) => (row.cpc === null ? '—' : row.cpc.toFixed(2)) },
    { key: 'intent', label: 'Intent', render: (row) => row.intent || '—' },
];

/** Keyword and content results of one client. Used by staff and, without `onUntrack` and `onPlan`, by the client portal. `onFollow(keyword, on)` gives true when it worked. */
export default function PerformanceDashboard({ data, onUntrack = null, onPlan = null, onFollow = null, onChanged = null, initialTab = TABS[0] }) {
    const { formatDate } = useDateFormatter();
    const [tab, setTab] = useState(initialTab);
    const [search, setSearch] = useState('');
    const metrics = Object.entries(data.metrics);
    const [all, setAll] = useState(false);
    const [added, setAdded] = useState('');
    const [shown, setShown] = useState(null);
    const [byMonth, setByMonth] = useState(null);
    const tabs = [...TABS, ...(data.domains ? ['Competitors'] : []), ...(data.reviews ? ['Reviews'] : [])];
    const tracked = data.keywords.filter((row) => (all || row.tracked) && row.keyword.includes(search.trim().toLowerCase()));

    async function add(event) {
        event.preventDefault();
        if (await onFollow({ keyword: added }, true)) setAdded('');
    }

    return (
        <>
            <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Performance sections" />
            <TabPanel tab={tab}>
                <div className="card-pad form-stack">
                    {tab === 'Overview' ? (
                        <>
                            {data.has_data ? <p className="muted">Positions as of {formatDate(data.updated_at)}.</p> : <EmptyState icon={BarChart3} title="No positions yet" copy="Figures appear here after Semrush is read or the first keyword file is imported." />}
                            {data.has_data ? (
                                <>
                                    <StatsGrid stats={[
                                        { label: 'Followed keywords', value: data.totals.tracked, trend: `${formatNumber(data.keywords.length)} known`, icon: KeyRound, variant: 'indigo' },
                                        { label: 'In the top 100', value: data.totals.ranked, icon: ListOrdered, variant: 'blue' },
                                        { label: 'In the top 10', value: data.totals.top_10, icon: Medal, variant: 'violet' },
                                        { label: 'In the top 3', value: data.totals.top_3, icon: Trophy, variant: 'emerald' },
                                    ]} />
                                    <div><h3 className="card-title">Keywords by position</h3><BarList rows={data.bands.map((band) => ({ label: `Positions ${band.label}`, value: band.count }))} format={formatNumber} /></div>
                                </>
                            ) : null}
                            <Traffic months={data.traffic} />
                            {metrics.length ? (
                                <ul className="list">{metrics.map(([name, points]) => <li className="list-row" key={name}><strong>{labelize(name)}</strong><span className="muted">{formatNumber(points[points.length - 1].value)} on {formatDate(points[points.length - 1].date)}</span></li>)}</ul>
                            ) : <p className="muted">No visits or enquiries yet. They appear here once a traffic file is imported or Google Analytics is connected.</p>}
                            <Sources sources={data.sources} problem={data.sync_problem} />
                            {data.content_return ? <ContentReturn result={data.content_return} clientId={data.client_id} onChanged={onChanged} /> : null}
                        </>
                    ) : null}
                    {tab === 'Content performance' ? (
                        <MoreTable rows={data.content} empty="Nothing has been published through the portal yet." rowKey={(row) => `${row.url}-${row.title}`} columns={[
                            { key: 'title', label: 'Piece', render: (row) => <><a className="client-link" href={row.url} target="_blank" rel="noopener noreferrer">{row.title}</a><span className="cell-sub">{row.type}</span>{row.months?.length ? <button className="client-link link-button" type="button" onClick={() => setByMonth(row)}>By month</button> : null}</> },
                            { key: 'published_at', label: 'Published', cellClassName: 'cell-nowrap', render: (row) => formatDate(row.published_at) },
                            { key: 'views', label: 'Views', render: (row) => number(row.views) },
                            { key: 'clicks', label: 'Clicks', render: (row) => number(row.clicks) },
                            { key: 'sessions', label: 'Visits', render: (row) => number(row.sessions) },
                            { key: 'enquiries', label: 'Enquiries', render: (row) => number(row.enquiries) },
                            { key: 'best_position', label: 'Best position', render: (row) => number(row.best_position) },
                            { key: 'keywords', label: 'Ranking keywords', render: (row) => number(row.keywords) },
                            { key: 'volume', label: 'Searches for its keyword', render: (row) => number(row.volume) },
                        ]} />
                    ) : null}
                    {tab === 'Intent and brand' ? (
                        <div className="grid-two divided">
                            <section><h3 className="card-title">By intent</h3>{data.intent.length ? <BarList rows={data.intent.map((row) => ({ label: labelize(row.label), value: row.count, note: row.traffic_share === null ? null : ` ${row.traffic_share}% of visits` }))} /> : <p className="muted">No keywords with an intent yet.</p>}</section>
                            <section><h3 className="card-title">Brand</h3><BarList rows={[{ label: 'With the brand name', value: data.brand.brand }, { label: 'Without it', value: data.brand.other }]} /></section>
                            <section><h3 className="card-title">Topics</h3><MoreTable rows={data.topics} empty="No keyword has a topic yet." rowKey={(row) => row.label} columns={[{ key: 'label', label: 'Topic' }, { key: 'count', label: 'Keywords' }, { key: 'ranked', label: 'In the top 100' }, { key: 'volume', label: 'Searches a month', render: (row) => number(row.volume) }, { key: 'traffic_share', label: 'Share of visits', render: (row) => share(row.traffic_share) }]} /></section>
                        </div>
                    ) : null}
                    {tab === 'Positions' && data.has_data ? <BarList rows={data.bands.map((band) => ({ label: `Positions ${band.label}`, value: band.count }))} format={formatNumber} /> : null}
                    {tab === 'Positions' ? <MoreTable rows={data.keywords.filter((row) => row.position).sort((a, b) => a.position - b.position)} empty="No keyword is in the top 100 yet." rowKey={(row) => row.id} columns={COLUMNS} /> : null}
                    {tab === 'Pages' && data.pages?.length ? (
                        <>
                            <h3 className="card-title">Visits and searches, last 28 days</h3>
                            <MoreTable rows={data.pages} rowKey={(row) => row.page} columns={[
                                { key: 'page', label: 'Page', cellClassName: 'cell-break' },
                                ...[['clicks', 'Clicks'], ['impressions', 'Times shown'], ['position', 'Average position'], ['sessions', 'Visits'], ['conversions', 'Enquiries']].map(([key, label]) => ({ key, label, render: (row) => (row[key] === null ? '—' : formatNumber(row[key])) })),
                            ]} />
                            <h3 className="card-title">Ranking pages</h3>
                        </>
                    ) : null}
                    {tab === 'Pages' ? <MoreTable rows={data.urls} empty="No ranking pages yet." rowKey={(row) => row.url} columns={[{ key: 'url', label: 'Page', cellClassName: 'cell-break' }, { key: 'keywords', label: 'Ranking keywords' }, { key: 'top_10', label: 'In the top 10' }, { key: 'best', label: 'Most searched' }, { key: 'traffic_share', label: 'Share of visits', render: (row) => share(row.traffic_share) }]} /> : null}
                    {tab === 'Quick wins' ? (
                        <>
                            <p className="muted">Keywords in positions 4 to 20, most searched first. Small improvements here bring the most visits.</p>
                            <MoreTable rows={data.quick_wins} empty="No keyword is in positions 4 to 20." rowKey={(row) => row.id} columns={COLUMNS} />
                        </>
                    ) : null}
                    {tab === 'Gap analysis' ? <GapAnalysis gap={data.gap} onPlan={onPlan} /> : null}
                    {tab === 'Keyword tracker' ? (
                        <>
                            {onFollow ? <form className="filter-bar" onSubmit={add}><Input icon={Plus} label="Add a keyword" value={added} maxLength={200} required onChange={(event) => setAdded(event.target.value)} /><Button type="submit" variant="secondary">Follow</Button></form> : null}
                            <Checkbox checked={all} onChange={(event) => setAll(event.target.checked)}>Show every known keyword, also the ones nobody follows</Checkbox>
                            <SearchInput value={search} onChange={setSearch} placeholder="Search keywords" />
                            <MoreTable rows={tracked} empty="No keywords found." rowKey={(row) => row.id} columns={[
                                ...(onFollow ? [{ key: 'tracked', label: 'Follow', render: (row) => <input type="checkbox" aria-label={`Follow ${row.keyword}`} checked={row.tracked} onChange={(event) => onFollow({ id: row.id }, event.target.checked)} /> }] : []),
                                ...COLUMNS,
                                { key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.keyword}`} actions={[
                                    row.history.length ? { label: 'View history', icon: LineChart, onClick: () => setShown(row) } : null,
                                    onUntrack ? { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: `Delete "${row.keyword}"?`, description: 'Its position history is deleted too. To keep it, stop following the keyword instead.', confirmLabel: 'Delete keyword' }, onClick: () => onUntrack(row) } : null,
                                ]} /> },
                            ]} />
                        </>
                    ) : null}
                    {tab === 'Competitors' ? <DomainComparison data={data.domains} /> : null}
                    {tab === 'Reviews' ? <MoreTable rows={data.reviews} empty="No reviews recorded yet." rowKey={(row) => row.id} columns={[{ key: 'stars', label: 'Stars', cellClassName: 'cell-nowrap', render: (row) => `${row.stars} of 5` }, { key: 'reviewed_on', label: 'Date', cellClassName: 'cell-nowrap', render: (row) => formatDate(row.reviewed_on) }, { key: 'text', label: 'What they wrote', render: (row) => row.text || '—' }]} /> : null}
                </div>
            </TabPanel>
            {byMonth ? <Modal title={byMonth.title} description="Results by month since it went live." wide onClose={() => setByMonth(null)}><div className="form-stack"><MonthlyResults months={byMonth.months} /><MeasuringNote /></div></Modal> : null}
            {shown ? <Modal title={shown.keyword} description="Position in search results" onClose={() => setShown(null)}><PositionChart label={`Position of ${shown.keyword}`} points={shown.history.map((point) => ({ label: formatDate(point.date), value: point.position }))} /></Modal> : null}
        </>
    );
}
