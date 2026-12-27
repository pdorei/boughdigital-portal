import React from 'react';
import Select from '@/components/forms/Select';
import { getWorkspaces } from '@/api/workspaces';
import { useResource } from '@/hooks/useResource';

const loadActive = () => getWorkspaces({ status: 'active', per_page: 100 });

/** The active workspaces to choose from. The first option means none. */
export default function WorkspaceSelect({ value, onChange, error, label = 'Workspace', none = 'Choose a workspace' }) {
    const { data, error: loadError } = useResource(loadActive);

    return (
        <Select
            label={label}
            value={value ?? ''}
            onChange={(event) => onChange(event.target.value === '' ? null : Number(event.target.value))}
            options={[{ value: '', label: none }, ...(data || []).map((workspace) => ({ value: workspace.id, label: workspace.name }))]}
            error={error || (loadError ? 'Could not load the workspaces.' : undefined)}
        />
    );
}
