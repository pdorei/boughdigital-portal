import { useCallback, useEffect, useRef, useState } from 'react';

// The CSS highlight lasts ~1.2s from when the row appears. The key is kept a
// little longer so a row that re-appears after a list reload still gets it.
const HIGHLIGHT_MS = 3000;

/**
 * Marks one table row as just created or updated for ~1.2s.
 *
 *   const [highlightKey, highlight] = useRowHighlight();
 *   highlight(saved.id);
 *   <Table highlightKey={highlightKey} … />
 */
export function useRowHighlight() {
    const [key, setKey] = useState(null);
    const timer = useRef(null);

    const highlight = useCallback((next) => {
        window.clearTimeout(timer.current);
        setKey(null);
        // A new frame lets the same row highlight again when saved twice.
        window.requestAnimationFrame(() => {
            setKey(next ?? null);
            timer.current = window.setTimeout(() => setKey(null), HIGHLIGHT_MS);
        });
    }, []);

    useEffect(() => () => window.clearTimeout(timer.current), []);

    return [key, highlight];
}
