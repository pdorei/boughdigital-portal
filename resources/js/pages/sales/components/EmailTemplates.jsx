import React, { useState } from 'react';
import { Eye, FileText, Pencil, Plus, Send, Trash2 } from 'lucide-react';
import { deleteEmailTemplate, getEmailTemplates, previewEmail, saveEmailTemplate, sendTestEmail } from '@/api/sales';
import FormModal from '@/components/forms/FormModal';
import Button from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

/** Our own texts for emails to leads, with variables. */
export default function EmailTemplates() {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, notify, run } = useAction();
    const resource = useResource(() => getEmailTemplates(workspaceSlug));
    const editable = can('sales.schedule.update');
    const [editing, setEditing] = useState(null);
    const [preview, setPreview] = useState(null);

    async function show(row) {
        const response = await run(() => previewEmail(workspaceSlug, { subject: row.subject, body: row.body }));
        if (response) setPreview(response.data);
    }

    const test = (row) => run(() => sendTestEmail(workspaceSlug, { subject: row.subject, body: row.body }), ({ data }) => (data.delivery === 'simulated' ? `Test mode: an email to ${data.to} was simulated. Nothing was sent.` : `Sent to ${data.to}.`));

    return (
        <Resource resource={resource} label="Loading texts">
            {(data) => (
                <div className="form-stack">
                    <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
                    <div className="between-row">
                        <p className="muted">Texts you can choose when you write to a lead.</p>
                        {editable ? <Button icon={Plus} variant="accent" onClick={() => setEditing({})}>Add text</Button> : null}
                    </div>
                    {data.templates.length ? (
                        <Table rows={data.templates} rowKey={(row) => row.id} columns={[
                            { key: 'name', label: 'Name' },
                            { key: 'subject', label: 'Subject' },
                            {
                                key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.name}`} actions={[
                                    { label: 'Preview', icon: Eye, onClick: () => show(row) },
                                    ...(editable ? [
                                        { label: 'Send a test to me', icon: Send, onClick: () => test(row) },
                                        { label: 'Edit', icon: Pencil, onClick: () => setEditing(row) },
                                        { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: `Delete ${row.name}?`, description: 'Emails that were already written keep their text.', confirmLabel: 'Delete' }, onClick: async () => { const response = await run(() => deleteEmailTemplate(workspaceSlug, row.id), 'Text deleted.'); if (response) resource.setData(response.data); } },
                                    ] : []),
                                ]} />,
                            },
                        ]} />
                    ) : <EmptyState icon={FileText} title="No texts yet" copy="Add a text to use it for more than one lead." />}
                    {editing ? (
                        <FormModal
                            title={editing.id ? 'Edit text' : 'Add text'}
                            wide
                            description="Write a variable as {{company}}. Add what to use when it is empty, such as {{city|your area}}."
                            fields={[{ name: 'name', label: 'Name', value: editing.name, required: true, maxLength: 120 }, { name: 'subject', label: 'Subject', value: editing.subject, required: true, maxLength: 200 }, { name: 'body', label: 'Text', type: 'textarea', rows: 10, value: editing.body, maxLength: 10000 }]}
                            onClose={() => setEditing(null)}
                            onSubmit={async (values) => {
                                const response = await saveEmailTemplate(workspaceSlug, values, editing.id);
                                resource.setData(response.data);
                                setEditing(null);
                                notify('Text saved.');
                            }}
                        >
                            <details><summary>Variables</summary><ul className="plain-list">{Object.entries(data.variables).map(([name, meaning]) => <li key={name}><code>{`{{${name}}}`}</code> {meaning}</li>)}<li>A column kept from an import works by its heading.</li></ul></details>
                        </FormModal>
                    ) : null}
                    {preview ? (
                        <Modal title="Preview" description="With an invented example. Our address and an unsubscribe link are added when it is sent." wide busy={busy} onClose={() => setPreview(null)} footer={<Button variant="secondary" onClick={() => setPreview(null)}>Close</Button>}>
                            <div className="form-stack">
                                {preview.open.length ? <p className="notice notice-warning">Not filled in: {preview.open.join(', ')}. Add what to use when it is empty, or check the name.</p> : null}
                                <strong>{preview.subject}</strong>
                                <p className="preserve-lines">{preview.body}</p>
                            </div>
                        </Modal>
                    ) : null}
                </div>
            )}
        </Resource>
    );
}
