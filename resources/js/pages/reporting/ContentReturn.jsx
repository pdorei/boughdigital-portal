import React, { useState } from 'react';
import { CalendarCheck, CalendarDays, Coins, Hash, MessageSquare, Plus, Scale, TrendingUp } from 'lucide-react';
import { saveCost } from '@/api/money';
import FormModal from '@/components/forms/FormModal';
import Modal from '@/components/ui/Modal';
import MoreTable from '@/components/ui/MoreTable';
import RowActions from '@/components/ui/RowActions';
import StatsGrid from '@/components/ui/StatsGrid';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { formatNumber } from '@/utils/formatNumber';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, monthName } from '@/utils/money';

const count = (value) => (value === null ? 'Not measured' : formatNumber(value));
const estimate = (value) => (value === null ? 'Not known' : formatMoney(value, 'AUD', 0));

/** Cost and estimated return of every finished piece. What is recorded and what is estimated stand under their own names. */
function Pieces({ pieces: { rows, totals }, clientId, onChanged }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const [months, setMonths] = useState(null);
    const [adding, setAdding] = useState(null);

    return (
        <section className="form-stack">
            <h3 className="card-title">Cost and return per piece</h3>
            <p className="muted">Recorded: writer pay, Claude, other costs and enquiries. Estimated: the return, which is each enquiry times the value agreed with the client. Only enquiries from visits that started on the page count. Google Analytics does not give the pages somebody read before that, so help from other pages cannot be measured.</p>
            <StatsGrid stats={[
                { label: 'Production cost', value: formatMoney(totals.cost, 'AUD', 0), trend: [totals.shared_cost ? `${formatMoney(totals.shared_cost, 'AUD', 0)} not for one piece` : null, totals.unfinished_cost ? `${formatMoney(totals.unfinished_cost, 'AUD', 0)} for pieces that are not finished` : null, totals.incomplete ? `${totals.incomplete} ${totals.incomplete === 1 ? 'piece has' : 'pieces have'} unknown costs` : null].filter(Boolean).join('. ') || 'All pieces', icon: Coins, variant: 'orange' },
                { label: 'Enquiries, recorded', value: count(totals.enquiries), icon: MessageSquare, variant: 'blue' },
                { label: 'Return, estimated', value: estimate(totals.returned), icon: TrendingUp, variant: 'emerald' },
                { label: 'Return on production cost', value: totals.ratio === null ? '—' : `${totals.ratio}x`, trend: totals.incomplete ? 'Not known while costs are missing' : 'Estimated', icon: Scale, variant: 'violet' },
            ]} />
            <MoreTable rows={rows} empty="No finished pieces yet." rowKey={(row) => row.id} columns={[
                { key: 'title', label: 'Piece', render: (row) => <><strong>{row.title}</strong>{row.missing.length ? <span className="cell-sub">Not known: {row.missing.join(', ')}</span> : null}</> },
                ...[['writer_cost', 'Writer pay'], ['ai_cost', 'Claude'], ['other_cost', 'Other costs'], ['cost', 'Total cost']].map(([key, label]) => ({ key, label, cellClassName: 'cell-nowrap', render: (row) => formatMoney(row[key]) })),
                { key: 'enquiries', label: 'Enquiries', render: (row) => count(row.enquiries) },
                { key: 'returned', label: 'Estimated return', cellClassName: 'cell-nowrap', render: (row) => <>{estimate(row.returned)}{row.ratio === null ? null : <span className="cell-sub">{row.ratio}x the cost</span>}</> },
                { key: 'payback_month', label: 'Paid back', cellClassName: 'cell-nowrap', render: (row) => (row.payback_month ? `Month ${row.payback_month}` : row.missing.length ? 'Not known' : 'Not yet') },
                { key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.title}`} actions={[...(row.months.length ? [{ label: 'By month', icon: CalendarDays, onClick: () => setMonths(row) }] : []), ...(can('money.invoices.update') ? [{ label: 'Add cost', icon: Plus, onClick: () => setAdding(row) }] : [])]} /> },
            ]} />
            {totals.pieces > rows.length ? <p className="muted text-sm">The list shows the newest {rows.length} of {totals.pieces} pieces. The totals are of all pieces.</p> : null}
            <p className="muted text-sm">Claude costs count from the day the portal started to record them per piece.</p>
            {months ? (
                <Modal title={months.title} description="Enquiries are recorded, the return is estimated." onClose={() => setMonths(null)}>
                    <ul className="list">{[...months.months].reverse().map((row) => <li className="list-row" key={row.month}><strong>{monthName(Number(row.month.slice(5)))} {row.month.slice(0, 4)}</strong><span className="muted">{row.enquiries === null ? 'Enquiries not measured' : `${formatNumber(row.enquiries)} enquiries, ${estimate(row.returned)}`}</span></li>)}</ul>
                </Modal>
            ) : null}
            {adding ? (
                <FormModal
                    title="Add cost"
                    description={`For "${adding.title}". It also counts in the costs under Accounting. Writer pay and Claude are counted already.`}
                    fields={[
                        { name: 'description', label: 'Description', required: true, maxLength: 200 },
                        { name: 'month', label: 'Month', type: 'month', icon: CalendarDays, value: new Date().toLocaleDateString('en-CA').slice(0, 7), required: true, pattern: '[0-9]{4}-[0-9]{2}', half: true },
                        { name: 'amount_aud', label: 'Amount in AUD', type: 'number', min: 0.01, step: 0.01, icon: Hash, required: true, half: true },
                    ]}
                    onClose={() => setAdding(null)}
                    onSubmit={async (values) => { await saveCost(workspaceSlug, { ...values, category: 'other', client_id: clientId, article_id: adding.id }); setAdding(null); onChanged?.(); }}
                />
            ) : null}
        </section>
    );
}

/** What the content has cost this client and what it returned. Only sent to people who may see prices. */
export default function ContentReturn({ result, clientId, onChanged }) {
    const { formatDate } = useDateFormatter();
    const pieces = result.pieces.rows.length ? <Pieces pieces={result.pieces} clientId={clientId} onChanged={onChanged} /> : null;
    if (!result.cost) return <><section><h3 className="card-title">Return on content</h3><p className="muted">This appears after the first invoice is issued{result.other_currencies ? ' with an exchange rate' : ''}.</p></section>{pieces}</>;

    const missing = result.rate_missing ? 'There is no exchange rate for the currency of this client yet, so the value of an enquiry cannot be counted.' : result.enquiry_value === null ? 'Enter the value of an enquiry in the client’s terms to see the return.' : 'Import a traffic file with an Enquiries column to see the return.';

    return (
        <>
            <section className="form-stack">
                <h3 className="card-title">Return on content</h3>
                <p className="muted">What the client paid against what their enquiries are estimated to be worth.</p>
                <StatsGrid stats={[
                    { label: 'Content cost', value: formatMoney(result.cost, result.currency, 0), trend: `Invoiced since ${formatDate(result.since)}`, icon: Coins, variant: 'orange' },
                    { label: 'Return, estimated', value: formatMoney(result.returned, result.currency, 0), trend: result.returned === null ? 'Not known yet' : `${formatNumber(result.enquiries)} enquiries at ${formatMoney(result.enquiry_value, result.currency, 0)}`, icon: TrendingUp, variant: 'emerald' },
                    { label: 'Return on cost', value: result.ratio === null ? '—' : `${result.ratio}x`, icon: Scale, variant: 'violet' },
                    { label: 'Paid back', value: result.payback_month === null ? 'Not yet' : `Month ${result.payback_month}`, icon: CalendarCheck, variant: 'cyan' },
                ]} />
                {result.returned === null ? <p className="muted">{missing}</p> : null}
                {result.other_currencies ? <p className="muted">Invoices without an exchange rate are not counted.</p> : null}
            </section>
            {pieces}
        </>
    );
}
