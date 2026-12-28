import React from 'react';
import { CalendarDays } from 'lucide-react';
import { updateCalendarEntry } from '@/api/content';
import { getCalendarClient, saveBrief } from '@/api/delivery';
import { updateTask } from '@/api/tasks';
import FormModal from '@/components/forms/FormModal';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

/** A former member keeps their place in the list, so saving a date never clears the owner. */
function withCurrent(people, row) {
    const known = !row.owner_id || people.some((person) => person.value === row.owner_id);

    return [{ value: '', label: 'Nobody' }, ...(known ? [] : [{ value: row.owner_id, label: row.owner || 'Current owner' }]), ...people];
}

function DateForm({ row, people = null, save, onClose, onSaved }) {
    const ownerField = row.kind === 'planned' ? 'assigned_writer_id' : 'assigned_to';

    async function submit(values) {
        // Only what changed, so nothing another person set meanwhile is put back.
        const before = { [ownerField]: row.owner_id ? String(row.owner_id) : null, due_date: row.due };
        const changes = Object.fromEntries(Object.entries(values).filter(([name, value]) => value !== before[name]));
        if (Object.keys(changes).length) await save(changes);
        onSaved();
    }

    return (
        <FormModal
            title={people ? 'Assign and set due date' : 'Set due date'}
            description={row.title}
            fields={[
                people && { name: ownerField, label: row.kind === 'planned' ? 'Writer' : 'Owner', type: 'select', options: withCurrent(people, row), value: row.owner_id },
                { name: 'due_date', label: 'Due date', type: 'date', icon: CalendarDays, value: row.due },
            ]}
            onClose={onClose}
            onSubmit={submit}
        />
    );
}

/** The writer of a planned entry must have access to its client, so the list comes from there. */
function PlannedDate(props) {
    const { workspaceSlug } = useWorkspace();
    const { row, onClose } = props;
    const resource = useResource(() => getCalendarClient(workspaceSlug, row.client_id), [row.client_id]);

    if (!resource.data) return <Modal title="Assign and set due date" description={row.title} onClose={onClose}><Resource resource={resource} label="Loading writers">{() => null}</Resource></Modal>;

    return <DateForm {...props} people={resource.data.writers} save={(changes) => updateCalendarEntry(workspaceSlug, row.client_id, row.entry_id, changes)} />;
}

/** Sets the due date of a row in the action plan, and its owner. Pieces get their writer from the best-match list. */
export default function DateModal(props) {
    const { workspaceSlug } = useWorkspace();
    const { row, assignees } = props;

    if (row.kind === 'planned') return <PlannedDate {...props} />;
    if (row.kind === 'task') return <DateForm {...props} people={assignees} save={(changes) => updateTask(workspaceSlug, row.task_id, changes)} />;

    return <DateForm {...props} save={(changes) => saveBrief(workspaceSlug, row.article_id, changes)} />;
}
