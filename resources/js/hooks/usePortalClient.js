import { useState } from 'react';
import { useWorkspace } from '@/hooks/useWorkspace';

/**
 * The client an account with several clients is looking at, remembered for this
 * browser tab. Until one is chosen it is the first account. The server checks the choice against the account's own clients.
 */
export function usePortalClient() {
    const { workspaceSlug } = useWorkspace();
    const key = `portal-client:${workspaceSlug}`;
    const first = window.__BOUGH_APP__?.portalClient || {};
    const [client, setClient] = useState(() => {
        try {
            // A link in an email names its client, which wins over an earlier choice.
            if (first.id && Number(new URLSearchParams(window.location.search).get('client')) === first.id) {
                window.sessionStorage.setItem(key, JSON.stringify(first));
                return first;
            }
            return JSON.parse(window.sessionStorage.getItem(key)) || first;
        } catch {
            return first;
        }
    });

    return {
        clientId: client.id || null,
        clientName: client.name || null,
        choose: (next) => {
            setClient(next);
            try {
                window.sessionStorage.setItem(key, JSON.stringify(next));
            } catch {
                // Storage can be blocked; the choice then lasts for this page only.
            }
        },
    };
}
