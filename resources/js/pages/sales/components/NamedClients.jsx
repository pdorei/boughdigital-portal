import React from 'react';
import { getNamedClients, markNamedClient } from '@/api/sales';
import Checkbox from '@/components/forms/Checkbox';
import Resource from '@/components/ui/Resource';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

/** An Admin decides which clients a sales email may name. */
export default function NamedClients() {
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, run } = useAction();
    const resource = useResource(() => getNamedClients(workspaceSlug));

    async function mark(client, allowed) {
        const response = await run(() => markNamedClient(workspaceSlug, client.id, allowed), allowed ? `${client.name} may be named.` : `${client.name} is not named any more.`);
        if (response) resource.setData(response.data);
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <p className="muted">Sales can name these clients to leads in the same industry. Ask the client first. Everyone is off until you tick them.</p>
            <Resource resource={resource} label="Loading clients">
                {(clients) => (
                    <Table rows={clients} rowKey={(client) => client.id} columns={[
                        { key: 'name', label: 'Client' },
                        { key: 'industry', label: 'Industry', render: (client) => client.industry || <span className="table-muted">Not set, so never suggested</span> },
                        { key: 'may_be_named', label: 'In sales emails', render: (client) => <Checkbox checked={client.may_be_named} disabled={busy} onChange={(event) => mark(client, event.target.checked)}>May be named</Checkbox> },
                    ]} />
                )}
            </Resource>
        </div>
    );
}
