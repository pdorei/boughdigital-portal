import React from 'react';
import { Pencil } from 'lucide-react';
import DisplayField from '@/components/forms/DisplayField';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import TaskTime from '@/pages/tasks/components/TaskTime';
import { optionLabel } from '@/utils/options';

// Mirrors the TaskFormModal layout so viewing and editing a task share the same geometry.
export default function TaskDetailsModal({ task, base = null, onClose, onEdit }) {
    const { formatDate, formatDateTime } = useDateFormatter();
    const { options } = useWorkspace();

    return (
        <Modal title="View task" onClose={onClose} wide>
            <div className="detail-stack">
                {task.needs_date ? <p className="notice notice-warning">This task came from a client message and has no due date yet.{task.can?.update ? ' Choose Edit task to set one.' : ''}</p> : null}
                {task.message_id && base ? <p><a className="link" href={`${base}/inbox?message=${task.message_id}`}>Open the client message this task came from</a></p> : null}
                <DisplayField label="Title">{task.title}</DisplayField>
                <div className="form-row">
                    <DisplayField label="Client">{task.client?.name || 'No client (workspace task)'}</DisplayField>
                    <DisplayField label="Assignee">{task.assignee?.name || 'Unassigned'}</DisplayField>
                </div>
                <div className="form-row">
                    <DisplayField label="Status">
                        <Badge status={task.status}>{optionLabel(options.task_statuses, task.status)}</Badge>
                    </DisplayField>
                    <DisplayField label="Priority">{optionLabel(options.task_priorities, task.priority)}</DisplayField>
                </div>
                <div className="form-row">
                    <DisplayField label="Due date">{formatDate(task.due_date, 'No due date')}</DisplayField>
                    <DisplayField label="Estimated hours">{task.estimated_hours ?? 'Not estimated'}</DisplayField>
                </div>
                <div className="form-row">
                    <DisplayField label="Created">{formatDateTime(task.created_at)}</DisplayField>
                    <DisplayField label="Category">{task.category?.name || 'No category'}</DisplayField>
                </div>
                <DisplayField label="Description" multiline>{task.description || 'No description provided.'}</DisplayField>
                <TaskTime task={task} />
                {task.can?.update ? (
                    <div className="inline-actions action-group-end">
                        <Button icon={Pencil} variant="secondary" onClick={() => onEdit(task)}>Edit task</Button>
                    </div>
                ) : null}
            </div>
        </Modal>
    );
}
