import { Briefcase, Building2, Files, HardDrive, ListChecks, ShieldCheck, TriangleAlert, UserCheck, UserX, Users } from 'lucide-react';
import { formatNumber } from '@/utils/formatNumber';
import { NEEDS_ATTENTION } from '@/utils/statTones';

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
        ? { icon: TriangleAlert, ...NEEDS_ATTENTION }
        : { icon: ShieldCheck, variant: 'success', state: 'Healthy' };
}

function leaderStyle(count) {
    return Number(count) > 0
        ? { icon: UserX, ...NEEDS_ATTENTION }
        : { icon: UserCheck, variant: 'success', state: 'Healthy' };
}

const CHECKS = { 'Failed Jobs': failedJobsStyle, 'No Team Leader': leaderStyle };

/**
 * Adds the dashboard look to the statistics sent by the server. A statistic
 * without a style here gets a colour and no icon.
 */
export function platformStats(stats) {
    return stats.map((stat) => ({
        ...stat,
        value: typeof stat.value === 'number' ? formatNumber(stat.value) : stat.value,
        ...(CHECKS[stat.label]?.(stat.value) ?? STYLES[stat.label]),
    }));
}
