import React, { useEffect, useState } from 'react';
import { useMountTransition } from '@/hooks/useMountTransition';

export default function Toast({ message, tone = 'success' }) {
    const { mounted, motion } = useMountTransition(Boolean(message));
    // Keep the last message (and tone) on screen while it fades out.
    const [shown, setShown] = useState({ message, tone });

    useEffect(() => {
        if (message) setShown({ message, tone });
    }, [message, tone]);

    if (!mounted) {
        return null;
    }

    const current = message ? { message, tone } : shown;

    return (
        <div
            className={`status-message${current.tone === 'error' ? ' status-message-error' : ''}`}
            role={current.tone === 'error' ? 'alert' : 'status'}
            data-motion={motion}
        >
            {current.message}
        </div>
    );
}
