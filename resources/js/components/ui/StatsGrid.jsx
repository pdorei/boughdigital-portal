import React from 'react';
import MetricCard from '@/components/ui/MetricCard';

export default function StatsGrid({ stats }) {
    return (
        <div className="grid-stats">
            {stats.map((stat) => <MetricCard key={stat.label} label={stat.label} value={stat.value} note={stat.trend} />)}
        </div>
    );
}
