import React from 'react';

const ROWS = { table: 5, lines: 6 };

/**
 * Skeleton placeholder while data loads. The label is announced to screen
 * readers; the shapes reserve roughly the space of what replaces them.
 *
 * variant: "table" (rows, the default), "cards" (a stats row) or "lines"
 * (drawer and form content).
 */
export default function LoadingState({ label = 'Loading', variant = 'table' }) {
    return (
        <div className={`skeleton skeleton-${variant}`} role="status" aria-live="polite">
            <span className="sr-only">{label}</span>
            {variant === 'cards' ? (
                <div className="@container" aria-hidden="true">
                    <div className="grid-stats grid grid-cols-1 gap-4 @lg:grid-cols-2 @4xl:grid-cols-4">
                        {[0, 1, 2, 3].map((index) => (
                            <div key={index} className="card stat-card skeleton-card">
                                <span className="skeleton-bar skeleton-bar-short" />
                                <span className="skeleton-bar skeleton-bar-value" />
                                <span className="skeleton-bar" />
                            </div>
                        ))}
                    </div>
                </div>
            ) : (
                <div className="skeleton-rows" aria-hidden="true">
                    {Array.from({ length: ROWS[variant] || ROWS.table }, (_, index) => (
                        <div key={index} className="skeleton-row">
                            <span className="skeleton-bar" />
                            {variant === 'table' ? <span className="skeleton-bar skeleton-bar-short" /> : null}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
