import React from 'react';

/** Labelled horizontal bars for one measure. rows: [{ label, value, note, key }]; a label that is not text needs a key */
export default function BarList({ rows, max = null, format = String }) {
    const top = max ?? Math.max(...rows.map((row) => row.value || 0), 0);

    return (
        <ul className="bar-list">
            {rows.map((row) => (
                <li key={row.key ?? row.label}>
                    <span className="bar-list-label">{row.label}</span>
                    <span className="bar-list-value">{row.value === null || row.value === undefined ? 'No data' : format(row.value)}{row.note ? <small>{row.note}</small> : null}</span>
                    <span className="bar-list-track" aria-hidden="true"><i style={{ width: `${top && row.value ? Math.min((row.value / top) * 100, 100) : 0}%` }} /></span>
                </li>
            ))}
        </ul>
    );
}
