import React from 'react';
import MetricCard from '@/components/ui/MetricCard';

/**
 * stats: [{ label, value, trend, icon, variant, state, urgent }], see MetricCard.
 *
 * `featured` lays the tiles out in one, two or four columns. It follows the
 * width of the content area, not the screen, so the sidebar is accounted for.
 */
export default function StatsGrid({ stats, featured = false }) {
    const tiles = stats.map(({ trend, ...stat }) => <MetricCard key={stat.label} {...stat} note={trend} />);

    if (!featured) return <div className="grid-stats">{tiles}</div>;

    return (
        <div className="@container">
            <div className="grid-stats-featured grid auto-rows-fr grid-cols-1 gap-4 @lg:grid-cols-2 @4xl:grid-cols-4">{tiles}</div>
        </div>
    );
}
