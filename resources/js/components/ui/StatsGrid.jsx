import React from 'react';
import MetricCard from '@/components/ui/MetricCard';

const VARIANTS = ['indigo', 'blue', 'emerald', 'violet', 'orange', 'cyan'];

/** An even grid for each number of tiles. The last tile fills a row that would stay open. */
function columns(count) {
    if (count <= 2) return '@lg:grid-cols-2';
    if (count === 3) return '@2xl:grid-cols-3';
    if (count === 5) return '@lg:grid-cols-2 @lg:*:last:col-span-2 @3xl:grid-cols-3';
    if (count === 6) return '@lg:grid-cols-2 @3xl:grid-cols-3';

    return '@lg:grid-cols-2 @4xl:grid-cols-4';
}

/**
 * stats: [{ label, value, trend, icon, variant, state, urgent }], see MetricCard.
 *
 * Give every tile an `icon`. Without a `variant` the colour follows the place in
 * the row. The columns follow the width of the content area, not the screen, so
 * the sidebar and narrow cards are accounted for.
 */
export default function StatsGrid({ stats }) {
    return (
        <div className="@container">
            <div className={`grid-stats grid auto-rows-fr grid-cols-1 gap-4 ${columns(stats.length)}`}>
                {stats.map(({ trend, ...stat }, index) => <MetricCard key={stat.label} variant={VARIANTS[index % VARIANTS.length]} {...stat} note={trend} />)}
            </div>
        </div>
    );
}
