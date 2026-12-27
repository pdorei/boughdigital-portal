import React, { useState } from 'react';
import { CalendarDays, ChartColumn, FileCheck2, Handshake } from 'lucide-react';
import { getAgencyDashboard } from '@/api/reporting';
import ColumnChart from '@/components/charts/ColumnChart';
import Select from '@/components/forms/Select';
import Card from '@/components/ui/Card';
import DetailList from '@/components/ui/DetailList';
import Resource from '@/components/ui/Resource';
import StatsGrid from '@/components/ui/StatsGrid';
import Table from '@/components/ui/Table';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';
import { formatMoney, monthName } from '@/utils/money';

const percent = (value) => (value === null ? 'No data' : `${value}%`);
/** Label, text shown, and for the comparison the value and whether a higher one is better. */
const FIGURES = [
    ['Pieces', (writer) => writer.pieces, 'pieces', true],
    ['Words', (writer) => formatNumber(writer.words), 'words', true],
    ['Average score', (writer) => writer.score ?? 'No data', 'score', true],
    ['On time', (writer) => percent(writer.on_time), 'on_time', true],
];
const COSTS = [
    ['Cost', (writer) => formatMoney(writer.cost)],
    ['Cost a word', (writer) => formatMoney(writer.cost_per_word, 'AUD', 4), 'cost_per_word', false],
    ['Cost a piece', (writer) => formatMoney(writer.cost_per_piece), 'cost_per_piece', false],
];
const HOURS = ['Hours a week', (writer) => writer.hours ?? 'Not set'];

function isBetter(writer, other, key, higher) {
    const [mine, theirs] = [writer?.[key], other?.[key]];
    if (!key || mine == null || theirs == null) return false;

    return higher ? mine > theirs : mine < theirs;
}

function WriterCompare({ writers, figures }) {
    const [chosen, setChosen] = useState(['', '']);
    const options = [{ value: '', label: 'Choose a writer' }, ...writers.map((writer) => ({ value: writer.id, label: writer.name }))];
    const pick = (index, value) => setChosen(chosen.map((current, item) => (item === index ? value : current)));

    return (
        <Card title="Compare two writers" flat>
            <div className="form-row">
                {chosen.map((value, index) => {
                    const [writer, other] = [value, chosen[1 - index]].map((id) => writers.find((item) => String(item.id) === String(id)));

                    return (
                        <div className="form-stack" key={index}>
                            <Select label={index ? 'Second writer' : 'First writer'} value={value} onChange={(event) => pick(index, event.target.value)} options={options} />
                            {writer ? <DetailList single items={[...figures, HOURS].map(([label, read, key, higher]) => ({ label, value: isBetter(writer, other, key, higher) ? <strong>{read(writer)} <span className="stat-state">better</span></strong> : read(writer) }))} /> : <p className="muted">Their figures for this month appear here.</p>}
                        </div>
                    );
                })}
            </div>
        </Card>
    );
}

/** How the agency is doing. Costs and income are only there when the server includes them. */
export default function AgencyPerformance() {
    const { workspaceSlug } = useWorkspace();
    const resource = useResource(() => getAgencyDashboard(workspaceSlug));

    return (
        <Resource resource={resource} label="Loading agency performance">
            {({ pieces, sales, finance, writers }) => {
                const figures = [...FIGURES, ...(finance ? COSTS : [])];

                return (
                    <>
                        <StatsGrid stats={[
                            { label: 'Pieces today', value: pieces.today.value, trend: `${pieces.today.previous} yesterday`, variant: 'emerald', icon: FileCheck2 },
                            { label: 'Pieces in 7 days', value: pieces.week.value, trend: `${pieces.week.previous} in the 7 days before`, variant: 'blue', icon: CalendarDays },
                            { label: 'Pieces this month', value: pieces.month.value, trend: `${pieces.month.previous} by this day last month`, variant: 'violet', icon: ChartColumn },
                            { label: 'New sales this month', value: sales.count, trend: sales.count ? `${formatMoney(sales.value, 'AUD', 0)}${sales.unvalued ? `, ${sales.unvalued} without a value` : ''}` : 'None yet', variant: 'orange', icon: Handshake },
                        ]} />
                        {finance ? (
                            <Card title={`Income and costs in ${finance.year}`} padded>
                                {finance.available ? <ColumnChart label={`Income and costs by month in ${finance.year}`} series={['Income', 'Costs']} format={(value) => formatMoney(value, 'AUD', 0)} rows={finance.months.map((row) => ({ label: monthName(row.month), values: [row.income, row.costs] }))} /> : <p className="muted">No issued invoices or approved writer pay this year yet.</p>}
                                {finance.margin ? <p>Left after costs this year: <strong>{formatMoney(finance.margin.amount, 'AUD', 0)}</strong>, {finance.margin.percent}% of income.</p> : <p className="muted">The margin appears once there is income and every cost is known.</p>}
                                {finance.note ? <p className="muted text-sm">{finance.note}</p> : null}
                            </Card>
                        ) : null}
                        <Card title="Writers this month" padded>
                            {writers.length ? (
                                <div className="page-stack">
                                    <Table wide rows={writers} rowKey={(writer) => writer.id} columns={[
                                        { key: 'name', label: 'Writer', render: (writer) => <strong>{writer.name}</strong> },
                                        ...figures.map(([label, read]) => ({ key: label, label, cellClassName: 'cell-nowrap', render: read })),
                                    ]} />
                                    {writers.length > 1 ? <WriterCompare writers={writers} figures={figures} /> : null}
                                </div>
                            ) : <p className="muted">No active writers yet.</p>}
                        </Card>
                    </>
                );
            }}
        </Resource>
    );
}
