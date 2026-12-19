import React, { useState } from 'react';
import { useCountUp } from '@/hooks/useCountUp';
import { introPlays } from '@/utils/motion';

/**
 * A stat tile. The first visit to a page in a browser session staggers the
 * tiles in and counts plain numbers up; later visits and refreshed data show
 * the values directly.
 */
export default function MetricCard({ label, value, note }) {
    const [intro] = useState(() => introPlays());
    const shown = useCountUp(value, intro);

    return (
        <article className={`card stat-card${intro ? ' stat-card-intro' : ''}`}>
            <span className="stat-label">{label}</span>
            <span className="stat-value text-2xl">
                <span aria-hidden={shown !== value ? 'true' : undefined}>{shown}</span>
                {shown !== value ? <span className="sr-only">{value}</span> : null}
            </span>
            {note ? <span className="stat-note">{note}</span> : null}
        </article>
    );
}
