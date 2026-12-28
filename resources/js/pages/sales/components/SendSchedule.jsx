import React, { useState } from 'react';
import { BadgeCheck, CalendarClock, CircleX, Hourglass, Link2, Pause, Pencil, Play, Save, Send, Zap } from 'lucide-react';
import { approveSend, cancelSend, getSchedule, getSendReview, pauseSending, rewriteSend, updateSchedule } from '@/api/sales';
import Checkbox from '@/components/forms/Checkbox';
import FormModal from '@/components/forms/FormModal';
import Input from '@/components/forms/Input';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import StatsGrid from '@/components/ui/StatsGrid';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import EmailReview from '@/pages/sales/components/EmailReview';
import LeadDrawer from '@/pages/sales/components/LeadDrawer';

export default function SendSchedule({ choices, onChanged }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const resource = useResource(() => getSchedule(workspaceSlug));
    const editable = can('sales.schedule.update');
    const [modal, setModal] = useState(null);
    const [openId, setOpenId] = useState(null);
    const [reviewId, setReviewId] = useState(null);

    async function change(action, message) {
        const response = await run(action, message);
        if (response) resource.setData(response.data);
    }

    function save(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        change(() => updateSchedule(workspaceSlug, { daily_limit: Number(form.get('daily_limit')), weekends: form.has('weekends'), booking_url: form.get('booking_url') || null }), 'Schedule updated.');
    }

    /** Saves one setting and keeps the others as they are. */
    async function update(schedule, values, message) {
        const { daily_limit, weekends } = schedule.settings;
        const response = await updateSchedule(workspaceSlug, { daily_limit, weekends, ...values });
        resource.setData(response.data);
        setModal(null);
        notify(message);
        onChanged();
    }

    async function toggleReview(schedule) {
        const review = !schedule.settings.review;
        if (!await run(() => update(schedule, { review }, review ? 'Every email needs an approval again.' : 'Emails leave without a review.'))) setModal(null);
    }

    async function toggle(schedule) {
        const automatic = !schedule.settings.automatic;
        if (!await run(() => update(schedule, { automatic }, automatic ? 'Automatic sending is on.' : 'Automatic sending is off. Planned automatic emails were cancelled.'))) setModal(null);
    }

    return (
        <Resource resource={resource} label="Loading schedule">
            {(schedule) => (
                <div className="form-stack">
                    <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
                    <section className={`between-row${schedule.settings.paused ? ' notice notice-warning' : ''}`} aria-label="Sending">
                        <div>
                            <h3 className="card-title">Sending <Badge status={schedule.settings.paused ? 'paused' : 'active'}>{schedule.settings.paused ? 'Paused' : 'On'}</Badge></h3>
                            <p className="text-sm">{schedule.settings.paused ? `No first email or follow-up leaves.${schedule.settings.paused.by ? ` Paused by ${schedule.settings.paused.by} on ${formatDateTime(schedule.settings.paused.at)}.` : ''} Answers to people who wrote to us still go out.` : 'Pause holds every planned email. Nothing is lost.'}</p>
                        </div>
                        {editable ? (schedule.settings.paused
                            ? <Button icon={Play} variant="accent" onClick={() => change(() => pauseSending(workspaceSlug, false), 'Sending goes on. The waiting emails got new times.')} loading={busy}>Resume sending</Button>
                            : <Button icon={Pause} variant="secondary" onClick={() => change(() => pauseSending(workspaceSlug, true), 'Sending is paused.')} loading={busy}>Pause sending</Button>) : null}
                    </section>
                    <StatsGrid stats={[
                        { label: 'Sent today', value: schedule.sent, trend: schedule.limit_today < schedule.settings.daily_limit ? `Limit ${schedule.limit_today} today, growing to ${schedule.settings.daily_limit}` : `Limit ${schedule.settings.daily_limit}${schedule.simulated ? `. ${schedule.simulated} simulated` : ''}`, icon: Send, variant: 'blue' },
                        { label: 'Planned today', value: schedule.sends.filter((send) => send.status === 'scheduled').length, trend: schedule.timezone, icon: CalendarClock, variant: 'violet' },
                        { label: 'Waiting for a time', value: schedule.waiting, trend: schedule.settings.paused ? 'Held until you resume' : 'Planned on the next sending day', icon: Hourglass, variant: 'orange' },
                    ]} />
                    {schedule.review_total ? (
                        <section className="form-stack" aria-label="Waiting for approval">
                            <h3 className="card-title">Waiting for approval ({schedule.review_total})</h3>
                            <ul className="list">
                                {schedule.review.map((send) => (
                                    <li className="list-row" key={send.id}>
                                        <span><button className="client-link link-button" type="button" onClick={() => setOpenId(send.lead_id)}>{send.company}</button><span className="cell-sub">Email {send.step}: {send.subject}{send.automatic ? ' · Automatic' : ''}</span>{send.note ? <span className="cell-sub">{send.note}</span> : null}</span>
                                        {editable ? <span className="inline-actions"><Button icon={BadgeCheck} variant="secondary" disabled={busy} onClick={() => setReviewId(send.id)}>Review</Button><Button variant="secondary" disabled={busy} onClick={() => change(() => cancelSend(workspaceSlug, send.id), 'Email cancelled.')}>Cancel</Button></span> : null}
                                    </li>
                                ))}
                            </ul>
                            {schedule.review_total > schedule.review.length ? <p className="muted text-sm">The oldest {schedule.review.length} are shown.</p> : null}
                        </section>
                    ) : null}
                    {editable ? (
                        <form className="filter-bar" onSubmit={save} key={`${schedule.settings.daily_limit}-${schedule.settings.weekends}-${schedule.settings.booking_url}`}>
                            <Input icon={CalendarClock} name="daily_limit" type="number" min={schedule.limits[0]} max={schedule.limits[1]} label={`Emails per day (${schedule.limits[0]} to ${schedule.limits[1]})`} defaultValue={schedule.settings.daily_limit} required />
                            <Input icon={Link2} name="booking_url" type="url" label="Link to book a call" placeholder="https://" defaultValue={schedule.settings.booking_url || ''} />
                            <Checkbox name="weekends" defaultChecked={schedule.settings.weekends}>Send at weekends</Checkbox>
                            <Button type="submit" icon={Save} loading={busy}>Save</Button>
                        </form>
                    ) : null}
                    <p className="muted text-sm">Emails go out between 7:30 am and 9:00 pm with 3 to 30 minutes between them. A first email you send by hand follows the same hours and limit.</p>
                    <section className="between-row" aria-label="Review before sending">
                        <div>
                            <h3 className="card-title">Review before sending <Badge status={schedule.settings.review ? 'active' : 'default'}>{schedule.settings.review ? 'On' : 'Off'}</Badge></h3>
                            <p className="muted text-sm">{schedule.settings.review ? 'A person approves each first email and follow-up together with its page. A changed text needs a new approval.' : 'Emails leave without an approval.'}{schedule.may_change_review ? '' : ' Only an Admin can change this.'}</p>
                        </div>
                        {editable && schedule.may_change_review ? <Button icon={BadgeCheck} variant="secondary" onClick={() => setModal('review')} disabled={busy}>{schedule.settings.review ? 'Switch off' : 'Switch on'}</Button> : null}
                    </section>
                    <section className="between-row" aria-label="Warm-up">
                        <div>
                            <h3 className="card-title">Warm-up <Badge status={schedule.settings.warmup.enabled ? 'active' : 'default'}>{schedule.settings.warmup.enabled ? 'On' : 'Off'}</Badge></h3>
                            <p className="muted text-sm">{schedule.settings.warmup.enabled ? `Starts with ${schedule.settings.warmup.start} emails a day and grows to ${schedule.settings.daily_limit} in ${schedule.settings.warmup.days} days.` : 'Use it for a new mailbox: start with a few emails a day and grow slowly.'}</p>
                        </div>
                        {editable ? <Button icon={Pencil} variant="secondary" onClick={() => setModal('warmup')} disabled={busy}>Change warm-up</Button> : null}
                    </section>
                    <section className="between-row" aria-label="Automatic emails">
                        <div>
                            <h3 className="card-title">Automatic emails <Badge status={schedule.settings.automatic ? 'active' : 'default'}>{schedule.settings.automatic ? 'On' : 'Off'}</Badge></h3>
                            <p className="muted text-sm">{schedule.settings.automatic ? `Leads from a search or an import get their first email by themselves. Leads who do not answer get the follow-ups below. A reply stops them.${schedule.settings.review ? ' Each one waits for approval.' : ''}` : 'Nothing is written or planned without you.'}</p>
                        </div>
                        {editable ? <div className="inline-actions"><Button icon={Pencil} variant="secondary" onClick={() => setModal('texts')} disabled={busy}>Edit the texts</Button><Button icon={Zap} variant={schedule.settings.automatic ? 'secondary' : 'accent'} onClick={() => setModal('switch')} disabled={busy}>{schedule.settings.automatic ? 'Switch off' : 'Switch on'}</Button></div> : null}
                    </section>
                    <ol className="plain-list">{schedule.settings.steps.map((step, index) => <li key={step.days}>{index ? `After ${step.days} days` : 'First email'}: {step.subject}</li>)}</ol>
                    {schedule.sends.length ? (
                        <Table rows={schedule.sends} rowKey={(send) => send.id} columns={[
                            { key: 'company', label: 'Company', render: (send) => <><button className="client-link link-button" type="button" onClick={() => setOpenId(send.lead_id)}>{send.company}</button><span className="cell-sub">{send.subject}</span></> },
                            { key: 'time', label: 'Time', cellClassName: 'cell-nowrap', render: (send) => send.time || '—' },
                            { key: 'step', label: 'Email', render: (send) => <>{send.step}{send.automatic ? <span className="cell-sub">Automatic</span> : null}{send.approved_by ? <span className="cell-sub">Approved by {send.approved_by}, {formatDateTime(send.approved_at)}</span> : null}</> },
                            { key: 'status', label: 'Status', render: (send) => <><Badge status={send.status}>{send.status}</Badge>{send.failure ? <span className="cell-sub">{send.failure}</span> : null}{send.status === 'simulated' ? <span className="cell-sub">Not sent</span> : null}</> },
                            { key: 'actions', label: 'Actions', render: (send) => (editable && send.status === 'scheduled' ? <RowActions label={`Open actions for ${send.company}`} actions={[{ label: 'Cancel email', icon: CircleX, variant: 'danger', confirm: { title: 'Cancel this email?', description: `The email to ${send.company} will not be sent.`, confirmLabel: 'Cancel email', cancelLabel: 'Keep it' }, onClick: () => change(() => cancelSend(workspaceSlug, send.id), 'Email cancelled.') }]} /> : null) },
                        ]} />
                    ) : <EmptyState icon={CalendarClock} title={schedule.settings.paused ? 'Sending is paused' : 'Nothing planned today'} copy={schedule.settings.paused ? 'Emails get a time when you resume.' : 'Schedule an email from a lead.'} />}
                    {schedule.queue.length ? (
                        <>
                            <h3 className="card-title">{schedule.settings.paused ? 'Held during the pause' : 'Waiting for the next sending day'}</h3>
                            <ul className="list">{schedule.queue.map((send) => <li className="list-row" key={send.id}><span><button className="client-link link-button" type="button" onClick={() => setOpenId(send.lead_id)}>{send.company}</button><span className="cell-sub">{send.subject}</span></span>{editable ? <Button variant="secondary" disabled={busy} onClick={() => change(() => cancelSend(workspaceSlug, send.id), 'Email cancelled.')}>Cancel</Button> : null}</li>)}</ul>
                        </>
                    ) : null}
                    {modal === 'switch' ? (
                        <ConfirmDialog
                            title={schedule.settings.automatic ? 'Switch off automatic emails?' : 'Switch on automatic emails?'}
                            description={schedule.settings.automatic ? 'Automatic emails that are still waiting are cancelled. Emails you planned yourself stay.' : `${schedule.settings.review ? 'The portal writes the emails for new leads from a search or an import. Each one waits until a person approves it with its page.' : 'New leads from a search or an import are written to without another check: their proposal page is shared and the email is planned.'} Follow-ups go to leads first written to from now on. The daily limit and the unsubscribe list always apply.${schedule.live ? '' : ' Test mode is on, so nothing leaves the portal yet.'}`}
                            confirmLabel={schedule.settings.automatic ? 'Switch off' : 'Switch on'}
                            variant={schedule.settings.automatic ? 'danger' : 'primary'}
                            loading={busy}
                            onCancel={() => setModal(null)}
                            onConfirm={() => toggle(schedule)}
                        />
                    ) : null}
                    {modal === 'review' ? (
                        <ConfirmDialog
                            title={schedule.settings.review ? 'Switch off the review?' : 'Switch on the review?'}
                            description={schedule.settings.review ? 'New emails to leads can then leave without anyone reading them. Emails that wait for approval now keep waiting.' : 'Planned emails that nobody approved go back to the list for approval.'}
                            confirmLabel={schedule.settings.review ? 'Switch off' : 'Switch on'}
                            variant={schedule.settings.review ? 'danger' : 'primary'}
                            loading={busy}
                            onCancel={() => setModal(null)}
                            onConfirm={() => toggleReview(schedule)}
                        />
                    ) : null}
                    {reviewId ? (
                        <EmailReview
                            load={() => getSendReview(workspaceSlug, reviewId)}
                            rewrite={(values) => rewriteSend(workspaceSlug, reviewId, values)}
                            approve={async (approved) => {
                                const response = await approveSend(workspaceSlug, reviewId, approved);
                                resource.setData(response.data);
                                setReviewId(null);
                                notify('Approved. The email is in the schedule.');
                                onChanged();
                            }}
                            onClose={() => { setReviewId(null); resource.reload(); }}
                        />
                    ) : null}
                    {modal === 'warmup' ? (
                        <FormModal
                            title="Warm-up"
                            description="The limit is never higher than your emails per day."
                            fields={[{ name: 'enabled', label: 'Start slowly', type: 'checkbox', value: schedule.settings.warmup.enabled }, { name: 'start', label: 'Emails on the first day', type: 'number', min: 1, max: 100, required: true, value: schedule.settings.warmup.start, half: true }, { name: 'days', label: 'Days until the full limit', type: 'number', min: 1, max: 90, required: true, value: schedule.settings.warmup.days, half: true }]}
                            onClose={() => setModal(null)}
                            onSubmit={(values) => update(schedule, { warmup: { enabled: values.enabled, start: Number(values.start), days: Number(values.days) } }, 'Warm-up saved.')}
                        />
                    ) : null}
                    {modal === 'texts' ? (
                        <FormModal
                            title="Texts for leads"
                            wide
                            description="You can use {{name}}, {{company}} and {{link}}. A paragraph with {{link}} is left out when there is no page to show. Leave the text of a follow-up empty to drop it."
                            fields={[0, 1, 2, 3].flatMap((index) => {
                                const step = schedule.settings.steps[index];

                                return [
                                    index > 0 && { name: `days-${index}`, label: `Follow-up ${index}: days after the first email`, type: 'number', min: 1, max: 60, value: step?.days, half: true },
                                    { name: `subject-${index}`, label: index ? `Follow-up ${index}: subject` : 'First email: subject', value: step?.subject, maxLength: 200, half: index > 0, required: index === 0 },
                                    { name: `body-${index}`, label: index ? `Follow-up ${index}: text` : 'First email: text', type: 'textarea', rows: 7, value: step?.body },
                                ];
                            })}
                            onClose={() => setModal(null)}
                            onSubmit={(values) => update(schedule, { steps: [0, 1, 2, 3].filter((index) => index === 0 || values[`body-${index}`]).map((index) => ({ days: index ? Number(values[`days-${index}`]) : 0, subject: values[`subject-${index}`], body: values[`body-${index}`] })) }, 'Texts saved.')}
                        />
                    ) : null}
                    {openId ? <LeadDrawer id={openId} choices={choices} onClose={() => setOpenId(null)} onChanged={resource.reload} onDeleted={() => { setOpenId(null); resource.reload(); }} /> : null}
                </div>
            )}
        </Resource>
    );
}
