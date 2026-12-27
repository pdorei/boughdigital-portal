import { useCallback, useEffect, useRef, useState } from 'react';
import { getGeneration } from '@/api/delivery';

const POLL_MS = 3000;
export const isRunning = (generation) => ['queued', 'running'].includes(generation?.status);

/**
 * Follows work Claude does in the background until it is done or failed.
 * `follow(generation, note)` starts or resumes; onFinished gets the answer once.
 */
export function useGeneration(workspaceSlug, onFinished) {
    const [followed, setFollowed] = useState([]);
    const finished = useRef(onFinished);
    finished.current = onFinished;
    const follow = useCallback((generation, note = null) => setFollowed((current) => (current.some((item) => item.id === generation.id) ? current : [...current, { id: generation.id, note }])), []);
    const key = followed.map((item) => item.id).join(',');

    useEffect(() => {
        if (!key) return undefined;
        let stopped = false;
        let timer = null;
        async function look() {
            for (const item of followed) {
                const answer = await getGeneration(workspaceSlug, item.id).catch((error) => (error.status === 404 || error.status === 403 ? { data: { id: item.id, status: 'failed', message: error.message } } : null));
                if (stopped) return;
                if (answer && !isRunning(answer.data)) {
                    setFollowed((current) => current.filter((other) => other.id !== item.id));
                    finished.current(answer.data, item.note);
                }
            }
            if (!stopped) timer = window.setTimeout(look, POLL_MS);
        }
        timer = window.setTimeout(look, POLL_MS);

        return () => {
            stopped = true;
            window.clearTimeout(timer);
        };
    }, [key, workspaceSlug]);

    return { follow, running: followed };
}
