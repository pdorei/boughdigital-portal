import React, { useState } from 'react';

const [W, H, PAD] = [600, 180, 8];

/**
 * Position in search results over time. The best position is at the top. A day
 * without a position leaves a gap. All values are also under "Show figures".
 *
 * points: [{ label, value: number | null }]
 */
export default function PositionChart({ points, label, none = 'Not in top 100' }) {
    const [active, setActive] = useState(null);
    const worst = Math.max(...points.map((point) => point.value || 1), 10);
    const x = (index) => (points.length === 1 ? W / 2 : PAD + (index / (points.length - 1)) * (W - 2 * PAD));
    const y = (value) => PAD + ((value - 1) / (worst - 1)) * (H - 2 * PAD);
    const path = points.map((point, index) => (point.value === null ? '' : `${index && points[index - 1].value !== null ? 'L' : 'M'}${x(index)} ${y(point.value)}`)).join('');
    const shown = points[active ?? points.length - 1];
    const text = (value) => (value === null ? none : `Position ${value}`);

    return (
        <figure className="chart" aria-label={label}>
            <div className="chart-readout" aria-live="polite"><strong>{shown.label}</strong><span>{text(shown.value)}</span></div>
            <svg className="chart-line" viewBox={`0 0 ${W} ${H}`} preserveAspectRatio="none" role="img" aria-label={`${label}. The figures are in the table below.`} onMouseLeave={() => setActive(null)}
                onMouseMove={(event) => { const box = event.currentTarget.getBoundingClientRect(); setActive(Math.min(points.length - 1, Math.max(0, Math.round(((event.clientX - box.left) / box.width) * (points.length - 1))))); }}>
                <path d={path} fill="none" stroke="var(--chart-1)" strokeWidth="2" strokeLinejoin="round" vectorEffect="non-scaling-stroke" />
                {/* A line without length and with round ends stays a circle when the chart is stretched. */}
                {points.map((point, index) => (point.value === null ? null : <path key={point.label} d={`M${x(index)} ${y(point.value)}h0`} stroke="var(--chart-1)" strokeWidth={active === index ? 11 : 7} strokeLinecap="round" vectorEffect="non-scaling-stroke" />))}
            </svg>
            <div className="between-row muted text-sm"><span>{points[0].label}</span><span>{points.length > 1 ? points[points.length - 1].label : ''}</span></div>
            <details className="chart-table">
                <summary>Show figures</summary>
                <table>
                    <thead><tr><th scope="col">Date</th><th scope="col">Position</th></tr></thead>
                    <tbody>{[...points].reverse().map((point) => <tr key={point.label}><th scope="row">{point.label}</th><td>{point.value ?? none}</td></tr>)}</tbody>
                </table>
            </details>
        </figure>
    );
}
