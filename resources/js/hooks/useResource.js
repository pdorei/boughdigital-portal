import { useCallback, useEffect, useRef, useState } from 'react';

/**
 * Loads one record or an unpaginated list. The last answer stays on screen
 * while `reload` runs or `deps` change; an older answer never replaces a newer one.
 */
export function useResource(fetcher, deps = []) {
    const fetcherRef = useRef(fetcher);
    fetcherRef.current = fetcher;
    const latest = useRef(0);
    const [state, setState] = useState({ data: null, response: null, loading: true, error: null });

    const load = useCallback(async () => {
        const request = ++latest.current;
        setState((current) => ({ ...current, loading: true, error: null }));

        try {
            const response = await fetcherRef.current();
            if (request === latest.current) setState({ data: response?.data ?? null, response, loading: false, error: null });
        } catch (error) {
            if (request === latest.current) setState((current) => ({ ...current, loading: false, error: error.message }));
        }
    }, []);

    useEffect(() => {
        load();

        return () => { latest.current += 1; };
        // The caller lists what the request depends on.
    }, deps);

    const setData = useCallback((data) => setState((current) => ({ ...current, data })), []);

    return { ...state, reload: load, setData };
}
