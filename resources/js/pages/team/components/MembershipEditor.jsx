import React from 'react';
import { Plus, UserMinus } from 'lucide-react';
import { useWorkspace } from '@/hooks/useWorkspace';
import Select from '@/components/forms/Select';
import Checkbox from '@/components/forms/Checkbox';
import Button from '@/components/ui/Button';
import RowActions from '@/components/ui/RowActions';
import WorkspaceRoleSelect from './WorkspaceRoleSelect';
import ClientAccessField from './ClientAccessField';

export default function MembershipEditor({ rows, setRows, errors }) {
    const { pageData } = useWorkspace();
    const workspaces = pageData.form_workspaces || [];
    const patch = (index, fields) => setRows(rows.map((row, i) => i === index ? { ...row, ...fields } : row));
    return <section className="form-section">
        <h3>Workspace memberships</h3>
        <div className="form-stack">
            {rows.map((row, i) => {
                const available = workspaces.filter(w => !rows.some((other, j) => i !== j && other.workspace_id === w.id));
                const clients = pageData.form_clients.filter(c => c.workspace_id === row.workspace_id);
                return <fieldset className="form-stack border-b border-slate-200 pb-4" key={i}>
                    <div className="form-row">
                        <Select label="Workspace" value={row.workspace_id} error={errors[`memberships.${i}.workspace_id`]?.[0]}
                            options={[{ value: '', label: 'Choose a workspace' }, ...available.map(w => ({ value: w.id, label: w.is_active ? w.name : `${w.name} (inactive)` }))]}
                            onChange={e => patch(i, { workspace_id: Number(e.target.value) || '', client_ids: [] })} />
                        <WorkspaceRoleSelect value={row.role} error={errors[`memberships.${i}.role`]?.[0]}
                            onChange={e => patch(i, { role: e.target.value })} />
                    </div>
                    <div className="between-row">
                        <Checkbox checked={row.is_active} onChange={e => patch(i, { is_active: e.target.checked })}>Active membership</Checkbox>
                        <RowActions label="Membership actions" actions={[{
                            label: 'Remove from workspace', icon: UserMinus, variant: 'danger',
                            confirm: { title: 'Remove this membership?', description: 'Saving will revoke access to this workspace and its clients. The account and its history will remain.', confirmLabel: 'Remove' },
                            onClick: () => setRows(rows.filter((_, j) => i !== j)),
                        }]} />
                    </div>
                    {row.workspace_id && <ClientAccessField collapsible role={row.role} clients={clients} selected={row.client_ids}
                        onChange={client_ids => patch(i, { client_ids })} />}
                </fieldset>;
            })}
            <Button variant="secondary" icon={Plus} disabled={rows.length >= workspaces.length}
                onClick={() => setRows([...rows, { workspace_id: '', role: '', is_active: true, client_ids: [] }])}>Add Workspace Membership</Button>
        </div>
    </section>;
}
