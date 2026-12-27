import React, { useState } from 'react';
import { CalendarSync, ChartNoAxesColumn, Sparkles } from 'lucide-react';
import { getCalendarResearch, planCalendar } from '@/api/delivery';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import AiPlanDialog from '@/pages/clients/components/content/calendar/AiPlanDialog';
import { formatNumber } from '@/utils/formatNumber';

/** What the calendar is based on, and planning next month from it. */
export default function PlanFromKeywords({ client, base, workspaceSlug, onPlanned, onError }) {
    const [asking, setAsking] = useState(false);
    const { formatDate } = useDateFormatter();
    const research = useResource(() => getCalendarResearch(workspaceSlug, client.id), [client.id]);
    const [plan, setPlan] = useState(null);
    const [busy, setBusy] = useState(false);
    const data = research.data;
    if (!data) return null;

    async function send(apply) {
        setBusy(true);
        try {
            const response = await planCalendar(workspaceSlug, client.id, apply);
            setPlan(apply ? null : response.data);
            if (apply) onPlanned(`${response.data.month} planned: ${response.data.entries.length} new entries.`);
        } catch (error) {
            setPlan(null);
            onError(error.message);
        } finally {
            setBusy(false);
        }
    }

    const gaps = data.gap.totals.filter((row) => ['missing', 'untapped'].includes(row.key)).reduce((sum, row) => sum + row.count, 0);

    return (
        <section className="notice form-stack" aria-label="Keyword research">
            <div className="between-row">
                <div>
                    <strong>{data.keywords ? `${formatNumber(data.keywords)} keywords, ${formatNumber(gaps)} of them gaps` : 'No keywords yet'}</strong>
                    <span className="cell-sub">{data.updated_at ? `Positions as of ${formatDate(data.updated_at)}` : 'Import a keyword file under Performance to plan from it.'}</span>
                </div>
                <div className="inline-actions">
                    <Button icon={ChartNoAxesColumn} variant="secondary" href={`${base}/performance?client=${client.id}&tab=gap`}>See gap analysis</Button>
                    {data.can_plan && data.keywords ? <Button icon={CalendarSync} variant="secondary" loading={busy} onClick={() => send(false)}>Rebuild calendar</Button> : null}
                    {data.can_plan && data.keywords && data.ai_available ? <Button icon={Sparkles} onClick={() => setAsking(true)}>Plan with Claude</Button> : null}
                </div>
            </div>
            {asking ? <AiPlanDialog client={client} onClose={() => setAsking(false)} onAccepted={(message) => { setAsking(false); onPlanned(message); }} /> : null}
            {plan ? (
                <Modal
                    title={`Plan for ${plan.month}`}
                    description={`Sized to ${formatNumber(plan.target)} words a month. Nothing changes until you save.`}
                    wide
                    onClose={() => setPlan(null)}
                    footer={<><Button variant="secondary" onClick={() => setPlan(null)}>Cancel</Button><Button loading={busy} disabled={!plan.entries.length && !plan.removed} onClick={() => send(true)}>Save this plan</Button></>}
                >
                    <div className="form-stack">
                        <p className="muted">{plan.kept} planned pieces stay as they are. {plan.removed} earlier proposals that nobody changed are replaced.</p>
                        {plan.entries.length ? (
                            <Table rows={plan.entries} rowKey={(row) => row.keyword} columns={[
                                { key: 'title', label: 'Piece', render: (row) => <><strong>{row.title}</strong><span className="cell-sub">{row.why}</span></> },
                                { key: 'volume', label: 'Searches a month', render: (row) => (row.volume === null ? '—' : formatNumber(row.volume)) },
                                { key: 'due', label: 'Due', cellClassName: 'cell-nowrap', render: (row) => formatDate(row.due) },
                            ]} />
                        ) : <p className="notice">There is nothing to add: the month is full, or every useful keyword already has a piece.</p>}
                    </div>
                </Modal>
            ) : null}
        </section>
    );
}
