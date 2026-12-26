import { Briefcase, Building2, Files, HardDrive, ListChecks, ShieldCheck, TriangleAlert, Users } from 'lucide-react';
import { formatNumber } from '@/utils/formatNumber';

const STYLES = {
    'Total Workspaces': { icon: Building2, variant: 'indigo' },
    'Total Users': { icon: Users, variant: 'blue' },
    'Total Clients': { icon: Briefcase, variant: 'emerald' },
    'Total Documents': { icon: Files, variant: 'violet' },
    'Total Tasks': { icon: ListChecks, variant: 'orange' },
    'Uploaded Storage': { icon: HardDrive, variant: 'cyan' },
};

function failedJobsStyle(count) {
    return Number(count) > 0
        ? { icon: TriangleAlert, variant: 'danger', state: 'Needs attention', urgent: true }
        : { icon: ShieldCheck, variant: 'success', state: 'Healthy' };
}

/**
 * Adds the dashboard look to the statistics sent by the server. A statistic
 * without a style here is shown as a plain tile.
 */
export function platformStats(stats) {
    return stats.map((stat) => ({
        ...stat,
        value: typeof stat.value === 'number' ? formatNumber(stat.value) : stat.value,
        ...(stat.label === 'Failed Jobs' ? failedJobsStyle(stat.value) : STYLES[stat.label]),
    }));
}
