import React from 'react';
import { formatNumber } from '@/utils/formatNumber';

/** Words the client approved this month against what was agreed. */
export default function WordsBar({ words }) {
    const share = words.expected ? Math.min(100, Math.round((words.delivered / words.expected) * 100)) : null;

    return (
        <div className="form-stack">
            <div className="between-row"><strong>{formatNumber(words.delivered)} words this month</strong><span className="muted">{words.expected ? `of ${formatNumber(words.expected)} agreed` : 'No monthly amount agreed'}</span></div>
            {share === null ? null : <div className="word-bar" role="progressbar" aria-label="Words this month" aria-valuenow={words.delivered} aria-valuemin={0} aria-valuemax={words.expected}><i style={{ width: `${share}%` }} /></div>}
        </div>
    );
}
