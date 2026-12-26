import React from 'react';

/**
 * A read-only value beside its label. Multiline values go under the label and
 * keep their line breaks. For a plain list of values use DetailList.
 */
export default function DisplayField({ label, multiline = false, children }) {
    return (
        <div className={`detail-item${multiline ? ' detail-item-block' : ''}`}>
            <span className="detail-label">{label}</span>
            <div className="detail-value">{children}</div>
        </div>
    );
}
