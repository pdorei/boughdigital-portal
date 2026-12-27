import { useEffect, useState } from 'react';
import { getClients } from '@/api/clients';
import { useWorkspace } from '@/hooks/useWorkspace';

/** The clients this person can open, for a select. Empty when the list cannot be loaded. */
export function useClientChoices(enabled = true) {
    const { workspaceSlug } = useWorkspace();
    const [clients, setClients] = useState([]);

    useEffect(() => {
        if (!enabled) return;
        getClients(workspaceSlug, { per_page: 100 }).then((response) => setClients(response.data.map((client) => ({ value: client.id, label: client.name })))).catch(() => setClients([]));
    }, [workspaceSlug, enabled]);

    return clients;
}
