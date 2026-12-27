import { useEffect, useRef } from 'react';
import { useAuth } from '@/hooks/useAuth';
import { useWorkspace } from '@/hooks/useWorkspace';
import { listen } from '@/realtime/connection';

const SETTLE_MS = 400;

/**
 * Loads again when something changed elsewhere. Topics: 'me', 'upwork',
 * 'client:<id>' or one of the workspace topics in RealtimeSignals. Changes
 * that arrive together, or while the tab is hidden, load once.
 */
export function useLive(topics, reload) {
    const { user } = useAuth();
    const { workspace } = useWorkspace();
    const reloadRef = useRef(reload);
    reloadRef.current = reload;
    const key = [topics].flat().filter(Boolean).join(',');

    useEffect(() => {
        if (!user || !key) return undefined;
        let timer = null;
        let missed = false;
        const run = () => {
            if (document.visibilityState === 'hidden') {
                missed = true;

                return;
            }
            missed = false;
            window.clearTimeout(timer);
            timer = window.setTimeout(() => reloadRef.current(), SETTLE_MS);
        };
        const onVisible = () => missed && run();
        document.addEventListener('visibilitychange', onVisible);
        const stops = key.split(',').map((topic) => {
            if (topic === 'me') return listen(`user.${user.id}`, run);
            if (topic === 'upwork') return listen('platform.upwork', run);
            if (!workspace) return () => {};

            return listen(`workspace.${workspace.id}.${topic.replace(':', '.')}`, run);
        });

        return () => {
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisible);
            stops.forEach((stop) => stop());
        };
    }, [key, user?.id, workspace?.id]);
}
