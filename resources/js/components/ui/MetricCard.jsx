import React, { useState } from 'react';
import { useCountUp } from '@/hooks/useCountUp';
import { introPlays } from '@/utils/motion';

/**
 * A stat tile. The first visit to a page in a browser session staggers the
 * tiles in and counts plain numbers up; later visits and refreshed data show
 * the values directly.
 *
 * With `variant` (indigo, blue, emerald, violet, orange, cyan, success or
 * danger) the tile gets a soft gradient and shows `icon`. `state` is a short
 * word after the note, for tiles whose colour carries a meaning. `urgent`
 * shows the tile at once, without the intro. A value in words is set smaller.
 */
export default function MetricCard({ label, value, note, icon: Icon = null, variant = null, state = null, urgent = false }) {
    const [intro] = useState(() => introPlays() && !urgent);
    const shown = useCountUp(value, intro);
    const words = typeof value === 'string' && /\p{L}{2}/u.test(value) && !/\d/.test(value);

    return (
        <article className={`card stat-card${variant ? ` stat-card-tinted stat-${variant}` : ''}${intro ? ' stat-card-intro' : ''}`}>
            <span className="stat-label">{label}</span>
            <span className={`stat-value${words ? ' stat-value-words' : ''}`}>
                <span aria-hidden={shown !== value ? 'true' : undefined}>{shown}</span>
                {shown !== value ? <span className="sr-only">{value}</span> : null}
            </span>
            {note || state ? <span className="stat-note">{note}{note && state ? ' · ' : null}{state ? <strong className="stat-state">{state}</strong> : null}</span> : null}
            {Icon ? <span className="stat-icon"><Icon size={20} aria-hidden="true" /></span> : null}
        </article>
    );
}
