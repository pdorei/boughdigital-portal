import React, { useState } from 'react';
import { CalendarPlus, CircleDashed, CircleX, Gem, Users } from 'lucide-react';
import BarList from '@/components/charts/BarList';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import MoreTable from '@/components/ui/MoreTable';
import StatsGrid from '@/components/ui/StatsGrid';
import { formatNumber } from '@/utils/formatNumber';

const OPEN = ['missing', 'untapped'];
const GAPS = {
    shared: { icon: Users, variant: 'blue' },
    missing: { icon: CircleX, variant: 'orange' },
    untapped: { icon: CircleDashed, variant: 'violet' },
    unique: { icon: Gem, variant: 'emerald' },
};

/** Keywords of this client compared with its competitors. `onPlan` adds the listed gaps to the calendar. */
export default function GapAnalysis({ gap, onPlan = null }) {
    const [kind, setKind] = useState('');
    const [cluster, setCluster] = useState('');
    const [busy, setBusy] = useState(false);
    if (!gap.rows.length) return <EmptyState icon={CalendarPlus} title="No gaps worked out yet" copy="Import a keyword file with a column for each competitor's domain, or with a Gap type column." />;

    const rows = gap.rows.filter((row) => (!kind || row.gap === kind) && (!cluster || row.cluster === cluster));
    const open = rows.filter((row) => OPEN.includes(row.gap)).slice(0, 50);
    const labels = Object.fromEntries(gap.totals.map((row) => [row.key, row.label]));

    async function plan() {
        setBusy(true);
        await onPlan(open.map((row) => row.id));
        setBusy(false);
    }

    return (
        <>
            <StatsGrid stats={gap.totals.map((row) => ({ label: row.label, value: formatNumber(row.count), trend: row.hint, ...GAPS[row.key] }))} />
            {gap.clusters.length ? <div><h3 className="card-title">Searches a month in missing and untapped topics</h3><BarList rows={gap.clusters.slice(0, 10).map((row) => ({ label: row.label, value: row.volume }))} format={formatNumber} /></div> : null}
            <div className="filter-bar">
                <Select label="Gap" value={kind} onChange={(event) => setKind(event.target.value)} options={[{ value: '', label: 'All' }, ...gap.totals.map((row) => ({ value: row.key, label: row.label }))]} />
                {gap.clusters.length ? <Select label="Topic" value={cluster} onChange={(event) => setCluster(event.target.value)} options={[{ value: '', label: 'All topics' }, ...gap.clusters.map((row) => ({ value: row.label, label: row.label }))]} /> : null}
                {onPlan && open.length ? <div className="inline-actions"><Button icon={CalendarPlus} variant="accent" loading={busy} onClick={plan}>{`Add ${open.length} ${open.length === 1 ? 'gap' : 'gaps'} to the calendar`}</Button></div> : null}
            </div>
            <MoreTable key={`${kind}-${cluster}`} rows={rows} empty="No keywords match." rowKey={(row) => row.id} columns={[
                { key: 'keyword', label: 'Keyword', render: (row) => <><strong>{row.keyword}</strong>{row.cluster ? <span className="cell-sub">{row.cluster}</span> : null}</> },
                { key: 'gap', label: 'Gap', render: (row) => labels[row.gap] },
                { key: 'position', label: 'Position', render: (row) => row.position ?? '—' },
                { key: 'competitors', label: 'Competitors', render: (row) => Object.entries(row.competitors).map(([domain, position]) => <span className="cell-sub break-all" key={domain}>{domain}: {position ?? '—'}</span>) },
                { key: 'volume', label: 'Searches a month', render: (row) => (row.volume === null ? '—' : formatNumber(row.volume)) },
            ]} />
        </>
    );
}
