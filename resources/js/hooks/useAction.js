import { useCallback, useRef, useState } from 'react';

/**
 * Runs one change at a time and reports it. The message may depend on the answer. `run` returns the answer, or null
 * when it failed (the message is then in `feedback`).
 *
 *   const { busy, feedback, run } = useAction();
 *   <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
 */
export function useAction() {
    const running = useRef(false);
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState({ message: null, tone: 'success' });

    const run = useCallback(async (action, message = null) => {
        if (running.current) return null;
        running.current = true;
        setBusy(true);

        try {
            const response = await action();
            const text = typeof message === 'function' ? message(response) : message;
            if (text) setFeedback({ message: text, tone: 'success' });

            return response ?? {};
        } catch (error) {
            setFeedback({ message: error.message, tone: 'error' });

            return null;
        } finally {
            running.current = false;
            setBusy(false);
        }
    }, []);

    const notify = useCallback((message, tone = 'success') => setFeedback({ message, tone }), []);

    return { busy, feedback, notify, run };
}
