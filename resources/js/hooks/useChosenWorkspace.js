import { useEffect, useState } from 'react';

const KEY = 'admin-workspace';
const CHANGED = 'admin-workspace:changed';

/** The workspace last chosen on a platform page, in this browser tab: { slug, name } or null. */
export function readChosenWorkspace() {
    try {
        return JSON.parse(window.sessionStorage.getItem(KEY));
    } catch {
        return null;
    }
}

export function storeChosenWorkspace({ slug, name }) {
    try {
        window.sessionStorage.setItem(KEY, JSON.stringify({ slug, name }));
    } catch {
        // Storage can be blocked; the choice then lasts for this page only.
    }
    window.dispatchEvent(new Event(CHANGED));
}

/** Follows the choice, for parts of the screen outside the page, such as the menu. */
export function useChosenWorkspace() {
    const [chosen, setChosen] = useState(readChosenWorkspace);

    useEffect(() => {
        const update = () => setChosen(readChosenWorkspace());
        window.addEventListener(CHANGED, update);
        update();

        return () => window.removeEventListener(CHANGED, update);
    }, []);

    return chosen;
}
