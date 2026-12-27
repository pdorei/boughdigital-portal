import { useCallback, useEffect, useRef, useState } from 'react';
import { savePiece } from '@/api/delivery';

const DELAY = 2500;

/**
 * Autosaves the title and text of a piece. One save runs at a time; typing
 * during a save starts another after it. A 409 stops saving so nothing of the
 * other person's work is overwritten, and the typed text stays on screen.
 *
 * state: saved, dirty, saving, error or conflict.
 */
export function useDraft(workspaceSlug, piece, enabled, onSaved) {
    const [draft, setDraft] = useState({ title: piece.title, body: piece.body });
    const [status, setStatus] = useState({ state: 'saved', message: null });
    const latest = useRef(draft);
    const revision = useRef(piece.revision);
    const saved = useRef({ title: piece.title, body: piece.body });
    const active = useRef(null);
    const blocked = useRef(false);
    const timer = useRef(null);
    const onSavedRef = useRef(onSaved);
    onSavedRef.current = onSaved;
    const isDirty = () => latest.current.title !== saved.current.title || latest.current.body !== saved.current.body;

    const flush = useCallback(async () => {
        window.clearTimeout(timer.current);
        while (active.current) await active.current;
        if (blocked.current) return false;
        if (!enabled || !isDirty()) return true;

        const sending = latest.current;
        setStatus({ state: 'saving', message: null });
        active.current = savePiece(workspaceSlug, piece.id, { ...sending, revision: revision.current })
            .then(({ data }) => {
                revision.current = data.revision;
                saved.current = sending;
                setStatus({ state: isDirty() ? 'dirty' : 'saved', message: null });
                onSavedRef.current?.(data);

                return true;
            })
            .catch((error) => {
                blocked.current = error.status === 409;
                setStatus({ state: blocked.current ? 'conflict' : 'error', message: error.message });

                return false;
            });
        const succeeded = await active.current;
        active.current = null;
        if (succeeded && isDirty()) timer.current = window.setTimeout(flush, DELAY);

        return succeeded;
    }, [workspaceSlug, piece.id, enabled]);

    const change = useCallback((next) => {
        latest.current = { ...latest.current, ...next };
        setDraft(latest.current);
        if (blocked.current) return;
        setStatus({ state: 'dirty', message: null });
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(flush, DELAY);
    }, [flush]);

    // A newer revision that this editor did not save. Unsaved typing is never replaced by it.
    useEffect(() => {
        if (piece.revision <= revision.current) return;
        window.clearTimeout(timer.current);
        if (isDirty()) {
            blocked.current = true;
            setStatus({ state: 'conflict', message: 'Someone else saved this piece while you were editing. Copy your changes, then load the latest version.' });

            return;
        }
        revision.current = piece.revision;
        saved.current = { title: piece.title, body: piece.body };
        latest.current = saved.current;
        setDraft(saved.current);
    }, [piece]);

    useEffect(() => {
        const warn = (event) => {
            if (isDirty()) event.preventDefault();
        };
        const shortcut = (event) => {
            if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 's') {
                event.preventDefault();
                flush();
            }
        };
        window.addEventListener('beforeunload', warn);
        window.addEventListener('keydown', shortcut);

        return () => {
            window.clearTimeout(timer.current);
            window.removeEventListener('beforeunload', warn);
            window.removeEventListener('keydown', shortcut);
        };
    }, [flush]);

    return { draft, change, flush, status };
}
