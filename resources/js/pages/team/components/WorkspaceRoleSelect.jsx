import React from 'react';
import Select from '@/components/forms/Select';
import { useWorkspace } from '@/hooks/useWorkspace';

export default function WorkspaceRoleSelect({ value, onChange, error }) {
    const { options } = useWorkspace();
    const choices = options.workspace_roles;
    const retained = value && !choices.some(item => item.value === value);
    const label = options.workspace_role_filters.find(item => item.value === value)?.label;
    const pending = options.pending_workspace_roles.includes(value);

    return <div className="field-with-hint">
        <Select label="Role" value={retained ? '' : value} onChange={onChange} error={error}
            options={[{ value: '', label: retained ? `Keep ${label} (legacy)` : 'Choose a role', disabled: true }, ...choices]} />
        {value === options.directory_role && <p className="field-hint">Read-only access to the names and websites of selected clients only.</p>}
        {pending && <p className="field-hint" role="status">This role can open the workspace but has no features enabled yet, even with selected clients.</p>}
    </div>;
}
