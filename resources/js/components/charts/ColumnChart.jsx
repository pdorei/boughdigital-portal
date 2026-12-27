import React, { useState } from 'react';

const COLOURS = ['var(--chart-1)', 'var(--chart-2)'];

/**
 * One or two series side by side, on one axis. Every value is also in the
 * table under "Show figures", so the tooltip is never the only way to read it.
 *
 * rows: [{ label, values: [number | null, …] }], series: names in order.
 */
export default function ColumnChart({ rows, series, format = String, label }) {
    const [active, setActive] = useState(null);
    const max = Math.max(...rows.flatMap((row) => row.values.map((value) => value || 0)), 0);
    const shown = active === null ? null : rows[active];

    return (
        <figure className="chart" aria-label={label}>
            {series.length > 1 ? (
                <figcaption className="chart-legend">
                    {series.map((name, index) => <span key={name}><i style={{ background: COLOURS[index] }} aria-hidden="true" />{name}</span>)}
                </figcaption>
            ) : null}
            <div className="chart-readout" aria-live="polite">
                {shown ? <><strong>{shown.label}</strong>{series.map((name, index) => <span key={name}><b>{shown.values[index] === null ? 'No figure' : format(shown.values[index])}</b> {name}</span>)}</> : <span className="muted">Highest: {format(max)}. Point at a column for its figures.</span>}
            </div>
            <div className="chart-columns" onMouseLeave={() => setActive(null)}>
                {rows.map((row, index) => (
                    <button
                        key={row.label}
                        type="button"
                        className={`chart-column${active === index ? ' is-active' : ''}`}
                        aria-label={`${row.label}: ${series.map((name, item) => `${name} ${row.values[item] === null ? 'no figure' : format(row.values[item])}`).join(', ')}`}
                        onMouseEnter={() => setActive(index)}
                        onFocus={() => setActive(index)}
                        onClick={() => setActive(index)}
                    >
                        <span className="chart-bars">
                            {row.values.map((value, item) => <i key={series[item]} style={{ height: `${max && value > 0 ? Math.max((value / max) * 100, 1.5) : 0}%`, background: COLOURS[item] }} />)}
                        </span>
                        <span className="chart-label">{row.label}</span>
                    </button>
                ))}
            </div>
            <details className="chart-table">
                <summary>Show figures</summary>
                <table>
                    <thead><tr><th scope="col">Period</th>{series.map((name) => <th key={name} scope="col">{name}</th>)}</tr></thead>
                    <tbody>{rows.map((row) => <tr key={row.label}><th scope="row">{row.label}</th>{row.values.map((value, item) => <td key={series[item]}>{value === null ? '—' : format(value)}</td>)}</tr>)}</tbody>
                </table>
            </details>
        </figure>
    );
}
