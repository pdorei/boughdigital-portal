import React, { useState } from 'react';
import { CalendarDays, Hash, Pencil, Plus, Trash2 } from 'lucide-react';
import { deleteCost, getCosts, saveCost } from '@/api/money';
import FormModal from '@/components/forms/FormModal';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import MoreTable from '@/components/ui/MoreTable';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, monthName } from '@/utils/money';
import { optionLabel } from '@/utils/options';

const THIS_YEAR = new Date().getFullYear();

/** Tools, team and other costs by month. Writer pay is worked out by the portal and not entered here. */
export default function Costs() {
    const { workspaceSlug } = useWorkspace();
    const { feedback, notify, run } = useAction();
    const [year, setYear] = useState(THIS_YEAR);
    const [extra, setExtra] = useState(null);
    const [editing, setEditing] = useState(null);
    const resource = useResource(() => getCosts(workspaceSlug, year).then((response) => { setExtra(response); return response; }), [year]);

    async function remove(cost) {
        if (await run(() => deleteCost(workspaceSlug, cost.id), 'Cost deleted.')) resource.reload();
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="filter-bar">
                <Select label="Year" value={year} onChange={(event) => setYear(Number(event.target.value))} options={[0, 1, 2, 3].map((back) => ({ value: THIS_YEAR - back, label: String(THIS_YEAR - back) }))} />
                {extra?.can_change ? <div className="inline-actions"><Button icon={Plus} variant="accent" onClick={() => setEditing({})}>Add cost</Button></div> : null}
            </div>
            <p className="muted">These count in the income and costs chart, together with writer pay. Enter them in AUD without GST. Bills in Xero appear by themselves once Xero is connected, so do not enter those here.</p>
            <Resource resource={resource} label="Loading costs">
                {(costs) => (
                    <MoreTable rows={costs} empty={`No costs entered for ${year}.`} rowKey={(cost) => cost.id} columns={[
                        { key: 'description', label: 'Cost', render: (cost) => <><strong>{cost.description}</strong><span className="cell-sub">{cost.category === 'xero' ? 'Bill in Xero' : optionLabel(extra?.categories, cost.category)}{cost.for ? ` · ${cost.for}` : ''}</span></> },
                        { key: 'month', label: 'Month', cellClassName: 'cell-nowrap', render: (cost) => `${monthName(Number(cost.month.slice(5)))} ${cost.month.slice(0, 4)}` },
                        { key: 'amount_aud', label: 'Amount', cellClassName: 'cell-nowrap', render: (cost) => formatMoney(cost.amount_aud) },
                        ...(extra?.can_change ? [{ key: 'actions', label: 'Actions', render: (cost) => (cost.category === 'xero' ? null : <RowActions label={`Open actions for ${cost.description}`} actions={[{ label: 'Edit', icon: Pencil, onClick: () => setEditing(cost) }, { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: `Delete "${cost.description}"?`, description: 'It no longer counts in the costs of that month.', confirmLabel: 'Delete cost' }, onClick: () => remove(cost) }]} />) }] : []),
                    ]} />
                )}
            </Resource>
            {editing ? (
                <FormModal
                    title={editing.id ? 'Edit cost' : 'Add cost'}
                    fields={[
                        { name: 'description', label: 'Description', value: editing.description, required: true, maxLength: 200 },
                        { name: 'month', label: 'Month', type: 'month', icon: CalendarDays, value: editing.month || new Date().toLocaleDateString('en-CA').slice(0, 7), required: true, half: true, pattern: '[0-9]{4}-[0-9]{2}', placeholder: '2027-01' },
                        { name: 'category', label: 'Kind', type: 'select', value: editing.category, options: extra.categories, half: true },
                        { name: 'amount_aud', label: 'Amount in AUD', type: 'number', min: 0.01, step: 0.01, icon: Hash, value: editing.amount_aud, required: true },
                    ]}
                    onClose={() => setEditing(null)}
                    onSubmit={async (values) => { await saveCost(workspaceSlug, values, editing.id); setEditing(null); notify('Cost saved.'); resource.reload(); }}
                />
            ) : null}
        </div>
    );
}
