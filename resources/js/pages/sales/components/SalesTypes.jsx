import React, { useState } from 'react';
import { Pencil, Plus } from 'lucide-react';
import { saveSalesType } from '@/api/sales';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import { useWorkspace } from '@/hooks/useWorkspace';

export default function SalesTypes({ types, onSaved }) {
    const { workspaceSlug } = useWorkspace();
    const [editing, setEditing] = useState(null);

    return (
        <div className="form-stack">
            <div className="between-row"><p className="muted">Where leads come from. A type that is switched off stays on existing leads.</p><Button icon={Plus} variant="accent" onClick={() => setEditing({})}>Add type</Button></div>
            <Table rows={types} rowKey={(type) => type.value} columns={[
                { key: 'label', label: 'Name' },
                { key: 'active', label: 'Status', render: (type) => <Badge status={type.active ? 'active' : 'default'}>{type.active ? 'Active' : 'Off'}</Badge> },
                { key: 'actions', label: 'Actions', render: (type) => <RowActions label={`Open actions for ${type.label}`} actions={[{ label: 'Edit', icon: Pencil, onClick: () => setEditing(type) }]} /> },
            ]} />
            {editing ? (
                <FormModal
                    title={editing.value ? 'Edit sales type' : 'Add sales type'}
                    fields={[{ name: 'name', label: 'Name', value: editing.label, required: true }, { name: 'is_active', label: 'Can be chosen for new leads', type: 'checkbox', value: editing.active ?? true }]}
                    onClose={() => setEditing(null)}
                    onSubmit={async (values) => {
                        await saveSalesType(workspaceSlug, values, editing.value);
                        setEditing(null);
                        onSaved();
                    }}
                />
            ) : null}
        </div>
    );
}
