import React from 'react';

/**
 * Label/value pairs on one line each, in as many columns as fit.
 *
 * items: { label, value, block }. `block` puts a long value under its label
 * across the full width. Falsy items are skipped.
 */
export default function DetailList({ items, single = false }) {
    return (
        <dl className={`detail-list${single ? ' detail-list-single' : ''}`}>
            {items.filter(Boolean).map(({ label, value, block = false }) => (
                <div key={label} className={`detail-item${block ? ' detail-item-block' : ''}`}>
                    <dt className="detail-label">{label}</dt>
                    <dd className="detail-value">{value}</dd>
                </div>
            ))}
        </dl>
    );
}
