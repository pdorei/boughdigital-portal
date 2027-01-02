import React, { useState } from 'react';
import { CalendarCheck, FileText, Reply, Send } from 'lucide-react';
import { getSalesOverview } from '@/api/sales';
import BarList from '@/components/charts/BarList';
import Badge from '@/components/ui/Badge';
import Resource from '@/components/ui/Resource';
import StatsGrid from '@/components/ui/StatsGrid';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useLive } from '@/hooks/useLive';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import LeadDrawer from '@/pages/sales/components/LeadDrawer';
import { formatNumber } from '@/utils/formatNumber';

const change = (now, before) => (now === before ? 'Same as the week before' : `${now > before ? '+' : ''}${now - before} on the week before`);
const bars = (steps) => steps.map((step) => ({ label: step.label, value: step.count }));

export default function SalesOverview({ choices }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const resource = useResource(() => getSalesOverview(workspaceSlug));
    const [openId, setOpenId] = useState(null);
    useLive('sales', resource.reload);

    return (
        <Resource resource={resource} label="Loading sales overview">
            {(data) => (
                <div className="form-stack">
                    <StatsGrid stats={[
                        { label: 'Sent today', value: data.sent_today, trend: `${data.paused ? 'Sending is paused. ' : ''}Limit ${data.daily_limit} a day${data.simulated_today ? `. ${data.simulated_today} simulated` : ''}${data.next_send ? `. Next at ${formatDateTime(data.next_send)}` : ''}`, icon: Send, variant: 'blue' },
                        { label: 'Replies', value: data.replies, trend: `Leads, last 7 days. ${change(data.replies, data.replies_before)}`, icon: Reply, variant: 'emerald' },
                        { label: 'Meetings', value: data.meetings_month, trend: 'Agreed this month', icon: CalendarCheck, variant: 'violet' },
                        { label: 'In the proposal queue', value: data.proposals_waiting, trend: `${formatNumber(data.queued)} emails waiting to be sent`, icon: FileText, variant: 'orange' },
                    ]} />
                    <h3 className="card-title">Waiting for you</h3>
                    {data.waiting_leads.length ? (
                        <ul className="list">
                            {data.waiting_leads.map((lead) => (
                                <li className="list-row" key={lead.id}>
                                    <span>
                                        <button className="client-link link-button" type="button" onClick={() => setOpenId(lead.id)}>{lead.company}</button>
                                        <span className="cell-sub">{lead.last || (lead.has_draft ? 'An email is written and waits for your check.' : lead.status === 'replied' ? 'Replied. Answer from the lead.' : 'The proposal is ready to send.')}</span>
                                    </span>
                                    <Badge status={lead.status}>{lead.status_label}</Badge>
                                </li>
                            ))}
                        </ul>
                    ) : <p className="muted">Nobody is waiting.</p>}
                    <div className="grid-two divided">
                        <div><h3 className="card-title">This month</h3><BarList format={formatNumber} rows={bars(data.month)} /></div>
                        <div className="form-stack">
                            <h3 className="card-title">All leads, by how far they got</h3>
                            <BarList format={formatNumber} rows={bars(data.funnel)} />
                            {data.lost ? <p className="muted text-sm">{formatNumber(data.lost)} lost leads are counted under Leads only.</p> : null}
                        </div>
                    </div>
                    {openId ? <LeadDrawer id={openId} choices={choices} onClose={() => setOpenId(null)} onChanged={resource.reload} onDeleted={() => { setOpenId(null); resource.reload(); }} /> : null}
                </div>
            )}
        </Resource>
    );
}
