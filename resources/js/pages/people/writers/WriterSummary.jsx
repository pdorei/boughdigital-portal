import React from 'react';
import { Clock, PenLine, Star, Type } from 'lucide-react';
import { getNotifications } from '@/api/inbox';
import { getOwnProfile } from '@/api/people';
import StatsGrid from '@/components/ui/StatsGrid';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useLive } from '@/hooks/useLive';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';

/** The figures at the top of a writer's home page. */
export function WriterNumbers({ pieces }) {
    const { workspaceSlug } = useWorkspace();
    const { data: profile } = useResource(() => getOwnProfile(workspaceSlug));
    const open = pieces.filter((piece) => !piece.done);

    return (
        <StatsGrid stats={[
            { label: 'In progress', value: open.length, trend: `${open.filter((piece) => piece.editable).length} with you now`, icon: PenLine, variant: 'blue' },
            { label: 'Approved words', value: profile ? formatNumber(profile.words) : '…', trend: 'Last 90 days', icon: Type, variant: 'emerald' },
            { label: 'Average score', value: profile ? profile.score ?? 'No scores' : '…', trend: profile?.tier || 'Scored by a Team Leader', icon: Star, variant: 'orange' },
            { label: 'On time', value: profile ? (profile.on_time === null ? 'No data' : `${profile.on_time}%`) : '…', trend: 'Submitted by the due date', icon: Clock, variant: 'violet' },
        ]} />
    );
}

/** The latest notifications beside the work. The bell keeps the full list and marks them as read. */
export function LatestNotifications() {
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const resource = useResource(() => getNotifications(workspaceSlug));
    useLive('me', resource.reload);
    const rows = (resource.data || []).slice(0, 6);

    return (
        <section aria-label="Latest notifications">
            <h3 className="card-title">Notifications</h3>
            {resource.error ? <p className="muted">{resource.error}</p> : null}
            {rows.length ? (
                <ul className="list">
                    {rows.map((row) => <li className="list-row" key={row.id}><span>{row.path ? <a className="client-link" href={row.path}>{row.text}</a> : row.text}<span className="cell-sub">{formatDateTime(row.at)}{row.read ? '' : ' · Unread'}</span></span></li>)}
                </ul>
            ) : !resource.error && resource.data ? <p className="muted">Nothing yet.</p> : null}
        </section>
    );
}
