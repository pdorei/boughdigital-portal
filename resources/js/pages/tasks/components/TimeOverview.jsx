import React, { useState } from 'react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { deleteTaskCategory, getTaskCategories, getTimeTotals, saveTaskCategory } from '@/api/tasks';
import BarList from '@/components/charts/BarList';
import ColumnChart from '@/components/charts/ColumnChart';
import FormModal from '@/components/forms/FormModal';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMonthYear } from '@/utils/date';

const hours = (value) => `${value} h`;
const monthName = (month) => formatMonthYear(`${month}-01`);
const bars = (rows) => rows.map((row) => ({ label: row.colour ? <span className="pillar-name"><i className="pillar-swatch" style={{ backgroundColor: row.colour }} aria-hidden="true" />{row.label}</span> : row.label, key: row.label, value: row.hours }));

function lastMonths() {
    const now = new Date();

    return Array.from({ length: 12 }, (_, back) => {
        const month = new Date(now.getFullYear(), now.getMonth() - back, 1);

        return `${month.getFullYear()}-${String(month.getMonth() + 1).padStart(2, '0')}`;
    });
}

/** Hours of a month by client, kind of work and person. No rates and no amounts. */
export default function TimeOverview({ clients = [] }) {
    const { workspaceSlug } = useWorkspace();
    const [filters, setFilters] = useState({ month: lastMonths()[0], client_id: '' });
    const resource = useResource(() => getTimeTotals(workspaceSlug, filters), [filters.month, filters.client_id]);

    return (
        <div className="page-stack">
            <div className="form-row">
                <Select label="Month" value={filters.month} onChange={(event) => setFilters({ ...filters, month: event.target.value })} options={lastMonths().map((month) => ({ value: month, label: monthName(month) }))} />
                <Select label="Client" value={filters.client_id} onChange={(event) => setFilters({ ...filters, client_id: event.target.value })} options={[{ value: '', label: 'All clients' }, ...clients]} />
            </div>
            <Resource resource={resource} label="Adding up hours">
                {(totals) => (
                    <>
                        <p><strong>{hours(totals.hours)}</strong> in {monthName(totals.month)}. {totals.everyone ? 'Hours of everyone on the tasks you can open.' : 'These are your own hours.'}</p>
                        {totals.hours ? (
                            <div className="grid-two divided">
                                <section><h3 className="card-title">By client</h3><BarList rows={bars(totals.clients)} format={hours} /></section>
                                <section><h3 className="card-title">By category</h3><BarList rows={bars(totals.categories)} format={hours} /></section>
                                {totals.people.length ? <section><h3 className="card-title">By person</h3><BarList rows={bars(totals.people)} format={hours} /></section> : null}
                            </div>
                        ) : <p className="muted">Nobody logged hours in this month. Open a task to log yours.</p>}
                        <section>
                            <h3 className="card-title">Month by month</h3>
                            <ColumnChart label="Hours by month" series={['Hours']} rows={totals.months.map((month) => ({ label: monthName(month.month), values: [month.hours] }))} />
                        </section>
                    </>
                )}
            </Resource>
            <Categories />
        </div>
    );
}

function Categories() {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { feedback, notify, run } = useAction();
    const resource = useResource(() => getTaskCategories(workspaceSlug));
    const [form, setForm] = useState(null);
    const manages = can('workspace.settings.update');

    async function save(values) {
        await saveTaskCategory(workspaceSlug, { name: values.name, colour: values.colour }, form.id);
        setForm(null);
        notify('Category saved.');
        resource.reload();
    }

    return (
        <section className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="between-row">
                <h3 className="card-title">Categories</h3>
                {manages ? <Button icon={Plus} variant="secondary" onClick={() => setForm({})}>Add category</Button> : null}
            </div>
            <Resource resource={resource} label="Loading categories">
                {(rows) => (rows.length ? (
                    <ul className="list">
                        {rows.map((row) => (
                            <li className="list-row" key={row.id}>
                                <span className="pillar-name"><i className="pillar-swatch" style={{ backgroundColor: row.colour }} aria-hidden="true" />{row.name}</span>
                                {manages ? <RowActions label={`Open actions for ${row.name}`} actions={[
                                    { label: 'Edit', icon: Pencil, onClick: () => setForm(row) },
                                    { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: `Delete "${row.name}"?`, description: 'Only a category without tasks can be deleted.', confirmLabel: 'Delete' }, onClick: async () => { if (await run(() => deleteTaskCategory(workspaceSlug, row.id), 'Category deleted.')) resource.reload(); } },
                                ]} /> : null}
                            </li>
                        ))}
                    </ul>
                ) : <p className="muted">No categories yet.{manages ? ' Add the kinds of work you want to count, for example Technical, SEO, Content or Design.' : ''}</p>)}
            </Resource>
            {form ? (
                <FormModal title={form.id ? 'Edit category' : 'Add category'} fields={[
                    { name: 'name', label: 'Name', value: form.name, maxLength: 60, required: true },
                    { name: 'colour', label: 'Colour', type: 'colour', value: form.colour || '#3b7a57' },
                ]} onClose={() => setForm(null)} onSubmit={save} />
            ) : null}
        </section>
    );
}
