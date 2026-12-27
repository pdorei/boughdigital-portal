import React, { useState } from 'react';
import { PenLine, TrendingUp } from 'lucide-react';
import { getRevenue } from '@/api/money';
import BarList from '@/components/charts/BarList';
import ColumnChart from '@/components/charts/ColumnChart';
import Select from '@/components/forms/Select';
import Resource from '@/components/ui/Resource';
import StatsGrid from '@/components/ui/StatsGrid';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, monthName } from '@/utils/money';

const THIS_YEAR = new Date().getFullYear();
const whole = (value) => formatMoney(value, 'AUD', 0);

export default function Revenue() {
    const { workspaceSlug } = useWorkspace();
    const [year, setYear] = useState(THIS_YEAR);
    const resource = useResource(() => getRevenue(workspaceSlug, year), [year]);

    return (
        <div className="form-stack">
            <div className="filter-bar"><Select label="Year" value={year} onChange={(event) => setYear(Number(event.target.value))} options={[0, 1, 2, 3].map((back) => ({ value: THIS_YEAR - back, label: String(THIS_YEAR - back) }))} /></div>
            <Resource resource={resource} label="Loading revenue">
                {(revenue) => (revenue.total ? (
                    <>
                        <p>Issued and paid invoices in {revenue.year}: <strong>{formatMoney(revenue.total)}</strong> without GST.{revenue.from_xero ? ` ${formatMoney(revenue.from_xero)} of it is from invoices that only exist in Xero.` : ''}</p>
                        <StatsGrid stats={[
                            { label: `Compared with ${revenue.year - 1}`, value: revenue.growth === null ? 'No figures' : `${revenue.growth > 0 ? '+' : ''}${revenue.growth}%`, trend: revenue.growth === null ? 'Nothing was invoiced' : `${whole(revenue.previous)} up to the same date`, icon: TrendingUp, variant: 'emerald' },
                            { label: 'Revenue per writer', value: revenue.per_writer === null ? '—' : whole(revenue.per_writer), trend: `${revenue.writers} writers with approved pieces`, icon: PenLine, variant: 'blue' },
                        ]} />
                        <ColumnChart label={`Revenue by month in ${revenue.year}`} series={['Revenue']} format={whole} rows={revenue.months.map((row) => ({ label: monthName(row.month), values: [row.total] }))} />
                        <h3 className="card-title">Top clients</h3>
                        <BarList format={whole} rows={revenue.top_clients.map((row) => ({ label: row.name, value: row.total }))} />
                    </>
                ) : <p className="muted">No issued invoices in {revenue.year}.</p>)}
            </Resource>
        </div>
    );
}
