import { useCallback, useEffect, useRef, useState } from 'react';
import { getCollaborationTicket } from '@/api/delivery';

const JOIN_MS = 6000;
const SAVE_MS = 12000;

/**
 * Edits a piece together with whoever else has it open. The server saves for
 * everyone; "saved" is shown only after it says so. Calls onUnavailable when it
 * cannot be joined, so the page can save the ordinary way instead.
 *
 * state: saved, dirty, offline, error or ended.
 */
export function useCollaboration(workspaceSlug, piece, active, { onChanged, onUnavailable, notify }) {
    const [session, setSession] = useState(null);
    const [people, setPeople] = useState([]);
    const [status, setStatus] = useState({ state: 'saved', message: null });
    const [title, setTitle] = useState(piece.title);
    const handlers = useRef({});
    handlers.current = { onChanged, onUnavailable, notify };
    const stage = useRef(piece.stage);
    stage.current = piece.stage;
    const live = useRef(null);
    const waiting = useRef([]);
    const state = useRef('saved');

    const show = useCallback((next, message = null) => {
        state.current = next;
        setStatus({ state: next, message });
    }, []);

    useEffect(() => {
        if (!active) return undefined;
        let stopped = false;
        let joined = false;
        let cleanUp = () => {};
        const giveUp = () => {
            if (stopped || joined) return;
            stopped = true;
            cleanUp();
            handlers.current.onUnavailable();
        };
        const patience = window.setTimeout(giveUp, JOIN_MS);

        Promise.all([import('yjs'), import('@hocuspocus/provider')]).then(([{ Doc }, { HocuspocusProvider, HocuspocusProviderWebsocket }]) => {
            if (stopped) return;
            const document = new Doc();
            const socket = new HocuspocusProviderWebsocket({ url: piece.collaboration.url, minDelay: 500, delay: 500, maxDelay: 5000 });
            const end = () => {
                show('ended', 'You can no longer open this piece. Copy anything you still need.');
                socket.disconnect();
                waiting.current.splice(0).forEach((done) => done(false));
            };
            const provider = new HocuspocusProvider({
                websocketProvider: socket,
                name: piece.collaboration.document,
                document,
                // A new ticket for every connection: rights are looked up again each time.
                token: () => getCollaborationTicket(workspaceSlug, piece.id).then(({ data }) => data.ticket, () => ''),
                onSynced: () => {
                    if (stopped) return;
                    if (!joined) {
                        joined = true;
                        window.clearTimeout(patience);
                        live.current = provider;
                        setTitle(document.getMap('meta').get('title') || '');
                        setSession({ document, provider });
                        document.getMap('meta').observe((event) => event.changes.keys.has('title') && setTitle(document.getMap('meta').get('title') || ''));
                        document.on('update', (update, origin) => {
                            if (origin !== provider) show(socket.status === 'connected' ? 'dirty' : 'offline');
                        });
                    } else if (state.current === 'offline') {
                        show('dirty');
                        provider.sendStateless('save');
                    }
                },
                onStatus: ({ status: connection }) => joined && connection !== 'connected' && state.current !== 'ended' && show('offline'),
                onAuthenticationFailed: () => {
                    if (!joined) return giveUp();

                    return end();
                },
                // The server looked again and this person may not be here any more.
                onClose: ({ event }) => joined && event?.reason === 'Forbidden' && end(),
                onAwarenessChange: ({ states }) => setPeople(states.filter(({ clientId, user }) => user?.name && clientId !== document.clientID).map(({ clientId, user }) => ({ key: clientId, ...user }))),
                onStateless: ({ payload }) => {
                    const message = JSON.parse(payload);
                    if (message.type === 'saved') {
                        if (!message.dirty && !provider.hasUnsyncedChanges) show('saved');
                        waiting.current.splice(0).forEach((done) => done(!message.dirty));
                        if (message.stage && message.stage !== stage.current) handlers.current.onChanged();
                    } else if (message.type === 'error') {
                        show('error', message.message);
                        waiting.current.splice(0).forEach((done) => done(false));
                    } else if (message.type === 'access') {
                        // Typing that arrived while the server still had this person as a reader was dropped. Offer it again.
                        if (message.edit) provider.forceSync();
                        handlers.current.onChanged();
                    } else if (message.type === 'replaced') {
                        show('saved');
                        waiting.current.splice(0).forEach((done) => done(false));
                        handlers.current.notify(message.refused ? 'This piece can no longer be edited. The saved text is shown.' : 'The text was changed elsewhere. The latest version is shown; anything unsaved is in the history.', 'warning');
                        handlers.current.onChanged();
                    }
                },
            });
            provider.attach();
            // Presence is sent even by people who only read.
            provider.setAwarenessField('here', true);
            cleanUp = () => {
                provider.destroy();
                socket.destroy();
                document.destroy();
            };
        }).catch((error) => {
            console.error('The shared editor could not start.', error);
            giveUp();
        });

        const warn = (event) => {
            if (joined && ['offline', 'error'].includes(state.current)) event.preventDefault();
        };
        window.addEventListener('beforeunload', warn);

        return () => {
            stopped = true;
            window.clearTimeout(patience);
            window.removeEventListener('beforeunload', warn);
            live.current = null;
            cleanUp();
        };
    }, [active, workspaceSlug, piece.id]);

    /** Resolves to true once the server has saved everything typed so far. */
    const flush = useCallback(() => {
        if (state.current === 'saved') return Promise.resolve(true);
        if (!live.current || ['offline', 'ended'].includes(state.current)) return Promise.resolve(false);

        return new Promise((resolve) => {
            const timer = window.setTimeout(() => resolve(false), SAVE_MS);
            waiting.current.push((result) => {
                window.clearTimeout(timer);
                resolve(result);
            });
            live.current.sendStateless('save');
        });
    }, []);

    /** After a step or a restored version: let everyone else see it at once. */
    const announce = useCallback(() => live.current?.sendStateless('check'), []);
    const changeTitle = useCallback((next) => live.current?.document.getMap('meta').set('title', next), []);

    return { session, people, status, title, changeTitle, flush, announce };
}
