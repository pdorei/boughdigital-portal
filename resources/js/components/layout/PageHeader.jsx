import React from 'react';
import { formatNumber } from '@/utils/formatNumber';

/** `count` is the record total of a listing; `status` is a badge shown beside the title. */
export default function PageHeader({ eyebrow, title, description, count = null, status = null, action = null }) {
    return (
        <div className="page-header">
            <div className="page-header-text">
                <div className="eyebrow">{eyebrow}</div>
                <div className="page-title-row">
                    <h1>{title}</h1>
                    {count !== null && count !== undefined ? <span className="count-pill" aria-label={`${count} records`}>{formatNumber(count)}</span> : null}
                    {status}
                </div>
                {description ? <p>{description}</p> : null}
            </div>
            {action ? <div className="page-header-actions">{action}</div> : null}
        </div>
    );
}
