import React, { useMemo } from 'react';
import Badge from '@/components/ui/Badge';
import { keywordUse } from '@/utils/keywords';

const VERDICTS = { missing: ['check', 'Not used'], low: ['check', 'Used too little'], good: ['done', 'Good'], high: ['check', 'A little high'], stuffed: ['overdue', 'Too often'] };

/** Live keyword use. */
export default function KeywordPanel({ piece, draft }) {
    const keywords = [piece.primary_keyword, ...piece.secondary_keywords].filter(Boolean);
    const rows = useMemo(() => keywords.map((keyword) => keywordUse(keyword, draft.title, draft.body)), [keywords.join('\n'), draft.title, draft.body]);

    return (
        <div className="form-stack">
            {rows.length ? (
                <ul className="list">
                    {rows.map((row, index) => (
                        <li className="list-row" key={row.keyword}>
                            <span><strong>{row.keyword}</strong>{index === 0 && piece.primary_keyword ? <span className="muted"> main</span> : null}<span className="cell-sub">{row.count} times, {row.density.toFixed(1)}% · {row.inTitle ? 'in title' : 'not in title'} · {row.inIntro ? 'in intro' : 'not in intro'}</span></span>
                            <Badge status={VERDICTS[row.verdict][0]}>{VERDICTS[row.verdict][1]}</Badge>
                        </li>
                    ))}
                </ul>
            ) : <p className="muted">Add keywords to the brief to follow them here.</p>}
            <p className="muted text-sm">Aim for 0.5% to 2.5% of the text. Above 3% reads as stuffing.</p>
        </div>
    );
}
