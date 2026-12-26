import { useEffect, useState } from 'react';
import { getNavBadges } from '@/api/adminNav';

const REFRESH_EVENT = 'nav-badges:refresh';

/**
 * Sidebar counts, fetched after the page renders so a failing count can never
 * break a page. Failures leave the badges empty. Null until the first load,
 * so the sidebar can tell a first load from a change.
 */
export function useNavBadges(enabled) {
    const [badges, setBadges] = useState(null);

    useEffect(() => {
        if (!enabled) return undefined;

        let cancelled = false;
        const load = () => getNavBadges()
            .then((response) => { if (!cancelled) setBadges(response.data || {}); })
            .catch(() => { if (!cancelled) setBadges({}); });

        load();
        window.addEventListener(REFRESH_EVENT, load);

        return () => {
            cancelled = true;
            window.removeEventListener(REFRESH_EVENT, load);
        };
    }, [enabled]);

    return badges;
}

/**
 * Ask the sidebar to reload its counts after an action changes them.
 */
export function refreshNavBadges() {
    window.dispatchEvent(new Event(REFRESH_EVENT));
}
