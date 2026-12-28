import { useEffect, useState } from 'react';
import { getNavBadges, getWorkspaceNavBadges } from '@/api/adminNav';
import { useLive } from '@/hooks/useLive';

const REFRESH_EVENT = 'nav-badges:refresh';

/**
 * Sidebar counts of the platform, or of one workspace, fetched after the page renders so a failing count can never
 * break a page. Failures leave the badges empty. Null until the first load,
 * so the sidebar can tell a first load from a change.
 */
export function useNavBadges(enabled, workspaceSlug = null) {
    const [badges, setBadges] = useState(null);
    useLive(enabled && workspaceSlug ? 'me' : null, refreshNavBadges);

    useEffect(() => {
        if (!enabled) return undefined;

        let cancelled = false;
        // Counts of one workspace never stand beside the name of another.
        setBadges(null);
        const load = () => (workspaceSlug ? getWorkspaceNavBadges(workspaceSlug) : getNavBadges())
            .then((response) => { if (!cancelled) setBadges(response.data || {}); })
            .catch(() => { if (!cancelled) setBadges({}); });

        load();
        window.addEventListener(REFRESH_EVENT, load);

        return () => {
            cancelled = true;
            window.removeEventListener(REFRESH_EVENT, load);
        };
    }, [enabled, workspaceSlug]);

    return badges;
}

/**
 * Ask the sidebar to reload its counts after an action changes them.
 */
export function refreshNavBadges() {
    window.dispatchEvent(new Event(REFRESH_EVENT));
}
