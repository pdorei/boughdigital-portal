import React, { useState } from 'react';
import { CalendarDays, Clock3, Pencil, Plus, Trash2 } from 'lucide-react';
import { deleteTime, getTimeEntries, logTime, updateTime } from '@/api/tasks';
import FormModal from '@/components/forms/FormModal';
import Button from '@/components/ui/Button';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

const today = () => new Date().toLocaleDateString('en-CA');

/** The hours on one task. Everyone changes only their own. */
export default function TaskTime({ task }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { feedback, notify, run } = useAction();
    const resource = useResource(() => getTimeEntries(workspaceSlug, { task_id: task.id, per_page: 100 }), [task.id]);
    const [form, setForm] = useState(null);

    async function save(values) {
        await (form.id ? updateTime(workspaceSlug, form.id, values) : logTime(workspaceSlug, task.id, values));
        setForm(null);
        notify('Hours saved.');
        resource.reload();
    }

    return (
        <section className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="between-row">
                <h3 className="card-title">Hours</h3>
                <Button icon={Plus} variant="secondary" onClick={() => setForm({})}>Log hours</Button>
            </div>
            <Resource resource={resource} label="Loading hours">
                {(rows) => (rows.length ? (
                    <ul className="list">
                        {rows.map((row) => (
                            <li className="list-row" key={row.id}>
                                <span><strong>{row.hours} h, {row.person}</strong><span className="cell-sub">{formatDate(row.worked_on)}{row.notes ? ` · ${row.notes}` : ''}</span></span>
                                {row.can.update ? (
                                    <RowActions label={`Open actions for ${row.hours} hours on ${formatDate(row.worked_on)}`} actions={[
                                        { label: 'Edit', icon: Pencil, onClick: () => setForm(row) },
                                        { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: 'Delete these hours?', description: 'They no longer count in the totals.', confirmLabel: 'Delete' }, onClick: async () => { if (await run(() => deleteTime(workspaceSlug, row.id), 'Hours deleted.')) resource.reload(); } },
                                    ]} />
                                ) : null}
                            </li>
                        ))}
                    </ul>
                ) : <p className="muted">No hours yet.</p>)}
            </Resource>
            {form ? (
                <FormModal
                    title={form.id ? 'Edit hours' : 'Log hours'}
                    submitLabel="Save hours"
                    fields={[
                        { name: 'hours', label: 'Hours', type: 'number', icon: Clock3, min: 0.05, max: 24, step: 0.05, value: form.hours, required: true, half: true },
                        { name: 'worked_on', label: 'Day', type: 'date', icon: CalendarDays, value: form.worked_on || today(), required: true, half: true },
                        { name: 'notes', label: 'What did you do?', type: 'textarea', rows: 3, value: form.notes },
                    ]}
                    onClose={() => setForm(null)}
                    onSubmit={save}
                />
            ) : null}
        </section>
    );
}
