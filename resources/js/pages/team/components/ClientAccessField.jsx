import React from 'react';
import { useWorkspace } from '@/hooks/useWorkspace';
import ClientAccessSelector from './ClientAccessSelector';

/** Client selection for one membership. Roles that reach every client have nothing to select. */
export default function ClientAccessField({ role, clients, selected, onChange, collapsible = false }) {
    const { options } = useWorkspace();
    if (options.all_client_roles.includes(role)) {
        return <p className="field-hint" role="status">Administrators automatically have access to all clients in this workspace.</p>;
    }
    const selector = <ClientAccessSelector clients={clients} selected={selected} onChange={onChange} />;

    return collapsible
        ? <details><summary className="cursor-pointer">Client access ({selected.length})</summary>{selector}</details>
        : selector;
}
