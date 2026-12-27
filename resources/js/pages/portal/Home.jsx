import React, { useEffect } from 'react';
import { ClipboardCheck, Globe, Type } from 'lucide-react';
import { chooseKeyword, getOverview } from '@/api/clientPortal';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import StatsGrid from '@/components/ui/StatsGrid';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { usePortalClient } from '@/hooks/usePortalClient';
import { useResource } from '@/hooks/useResource';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import PerformanceDashboard from '@/pages/reporting/PerformanceDashboard';
import { formatNumber } from '@/utils/formatNumber';

export default function ClientHome({ base }) {
    const { can } = usePermissions();
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { clientId, choose } = usePortalClient();
    const resource = useResource(() => getOverview(workspaceSlug, clientId), [clientId]);
    const overview = resource.data;
    const shownId = overview?.client.id;
    useLive(shownId ? `client:${shownId}` : null, resource.reload);

    const { feedback, run } = useAction();

    async function follow(keyword, on) {
        const response = await run(() => chooseKeyword(workspaceSlug, shownId, keyword, on), on ? 'You now follow this keyword.' : 'You no longer follow this keyword.');
        if (response) resource.setData({ ...overview, performance: response.data });

        return Boolean(response);
    }

    // Access to the remembered client may have ended; fall back to the first one.
    useEffect(() => {
        if (resource.error && clientId) choose({});
    }, [resource.error]);

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={workspaceName} title={overview?.client.name || 'Dashboard'} description="Your content, what needs your review and how it performs." />
            <Resource resource={resource} label="Loading your dashboard">
                {(data) => (
                    <>
                        {data.clients.length > 1 ? <div className="filter-bar"><Select label="Account" value={data.client.id} onChange={(event) => { const next = data.clients.find((item) => String(item.value) === event.target.value); choose({ id: next.value, name: next.label }); }} options={data.clients} /></div> : null}
                        {data.survey_open && can('portal.surveys.respond') ? <div className="notice notice-info between-row"><span>How are we doing? The survey takes two minutes.</span><Button variant="secondary" href={`${base}/survey`}>Answer</Button></div> : null}
                        <StatsGrid stats={[
                            { label: 'Waiting for your review', value: data.waiting.length, trend: 'Pieces', icon: ClipboardCheck, variant: 'orange' },
                            { label: 'Published', value: data.published, trend: 'Pieces so far', icon: Globe, variant: 'emerald' },
                            { label: 'Words this month', value: formatNumber(data.words.delivered), trend: data.words.expected ? `of ${formatNumber(data.words.expected)} agreed` : 'Approved by you', icon: Type, variant: 'blue' },
                        ]} />
                        {data.waiting.length ? (
                            <Card title="Ready for your review" padded>
                                <ul className="list">{data.waiting.map((piece) => <li className="list-row" key={piece.id}><a className="client-link" href={`${base}/content-plan?piece=${piece.id}`}>{piece.title}</a><span className="muted">{piece.due ? `Due ${formatDate(piece.due)}` : ''}</span></li>)}</ul>
                            </Card>
                        ) : null}
                        <Card title="Performance"><PerformanceDashboard key={data.client.id} data={data.performance} onFollow={can('portal.keywords.update') ? follow : null} /></Card>
                    </>
                )}
            </Resource>
        </div>
    );
}
