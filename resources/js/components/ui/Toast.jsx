import React, { useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { CircleAlert, CircleCheck, Info, TriangleAlert, X } from 'lucide-react';
import { useMountTransition } from '@/hooks/useMountTransition';

const ICONS = { success: CircleCheck, error: CircleAlert, warning: TriangleAlert, info: Info };
const VISIBLE_MS = 6000;

function toastRegion() {
    let region = document.getElementById('toast-region');

    if (!region) {
        region = document.createElement('div');
        region.id = 'toast-region';
        document.body.appendChild(region);
    }

    return region;
}

/**
 * Feedback after an action. tone: success, error, warning or info.
 *
 * With `stamp` (a value that is new for every event, such as the feedback
 * object) the message floats over the page, so it is seen wherever the page is
 * scrolled, and can be dismissed. Anything but an error also leaves by itself.
 * Without `stamp` it stays in place in the page.
 */
export default function Toast({ message, tone = 'success', stamp = null }) {
    const floating = stamp !== null;
    const [dismissed, setDismissed] = useState(false);
    const [held, setHeld] = useState(false);
    const open = Boolean(message) && !dismissed;
    const { mounted, motion } = useMountTransition(open);
    // Keep the last message (and tone) on screen while it fades out.
    const [shown, setShown] = useState({ message, tone });

    useEffect(() => {
        setDismissed(false);
        if (message) setShown({ message, tone });
    }, [message, tone, stamp]);

    useEffect(() => {
        if (!floating || !open || held || tone === 'error') return undefined;

        const timer = window.setTimeout(() => setDismissed(true), VISIBLE_MS);

        return () => window.clearTimeout(timer);
    }, [floating, open, held, tone, stamp]);

    if (!mounted) {
        return null;
    }

    const current = message ? { message, tone } : shown;
    const Icon = ICONS[current.tone] || CircleCheck;
    const content = (
        <div
            className={`status-message status-message-${current.tone}${floating ? ' is-floating' : ''}`}
            role={current.tone === 'error' ? 'alert' : 'status'}
            data-motion={motion}
            onMouseEnter={() => setHeld(true)}
            onMouseLeave={() => setHeld(false)}
            onFocus={() => setHeld(true)}
            onBlur={() => setHeld(false)}
        >
            <Icon size={18} aria-hidden="true" />
            <span>{current.message}</span>
            {floating ? <button type="button" aria-label="Dismiss message" onClick={() => setDismissed(true)}><X size={16} aria-hidden="true" /></button> : null}
        </div>
    );

    return floating ? createPortal(content, toastRegion()) : content;
}
