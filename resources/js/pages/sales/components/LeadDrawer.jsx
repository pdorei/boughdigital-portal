import React, { useEffect, useState } from 'react';
import { BadgeCheck, CalendarClock, Copy, FileText, ListChecks, Pencil, Send, Sparkles, Trash2, UserCheck } from 'lucide-react';
import { chosenFiles } from '@/api/client';
import { approveSend, cancelSend, checkLeadEmail, convertLead, deleteLead, draftFromTemplate, draftLeadMessage, getEmailTemplates, getLead, getSendReview, replyToLead, reviewLeadText, rewriteSend, scheduleLeadEmail, updateLead } from '@/api/sales';
import Checkbox from '@/components/forms/Checkbox';
import FilesInput from '@/components/forms/FilesInput';
import FormModal from '@/components/forms/FormModal';
import Select from '@/components/forms/Select';
import Textarea from '@/components/forms/Textarea';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import DetailList from '@/components/ui/DetailList';
import Drawer from '@/components/ui/Drawer';
import FileLinks from '@/components/ui/FileLinks';
import Resource from '@/components/ui/Resource';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import EmailReview from '@/pages/sales/components/EmailReview';
import { leadFields } from '@/pages/sales/components/leadFields';
import { useLeadChecks } from '@/pages/sales/components/useLeadChecks';
import LeadProposal from '@/pages/sales/components/LeadProposal';
import { formatNumber } from '@/utils/formatNumber';
import { formatMoney } from '@/utils/money';

export default function LeadDrawer({ id, choices, onClose, onChanged, onDeleted }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const resource = useResource(() => getLead(workspaceSlug, id), [id]);
    const [tab, setTab] = useState('Messages');
    const [modal, setModal] = useState(null);
    const [draft, setDraft] = useState({ body: '', subject: '', stamp: 0 });
    const lead = resource.data;
    // The email somebody is reading before it may leave: a planned one, or the one in the message box.
    const [review, setReview] = useState(null);
    const checks = useLeadChecks();
    const closeEdit = () => { setModal(null); checks.reset(); };
    const templates = useResource(() => (can('sales.schedule.view') ? getEmailTemplates(workspaceSlug) : Promise.resolve({ data: { templates: [] } })));
    const [check, setCheck] = useState(null);
    // The result belongs to the text that was checked.
    useEffect(() => setCheck(null), [draft.stamp]);
    const tabs = ['Messages', 'Details', ...(can('sales.proposals.view') ? ['Proposal'] : [])];
    const editable = can('sales.leads.update');

    async function change(action, message) {
        const response = await run(action, message);
        if (response) {
            if (response.data?.id === id) resource.setData(response.data);
            else resource.reload();
            onChanged();
        }

        return response;
    }

    async function reply(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const values = new FormData(form);
        const elsewhere = values.has('sent_elsewhere');
        const message = { body: values.get('body'), sent_elsewhere: elsewhere, files: chosenFiles(values) };
        const done = () => {
            setDraft({ body: '', subject: '', stamp: Date.now() });
            setCheck(null);
            form.reset();
        };
        const sent = choices.live ? 'Email sent.' : 'Recorded as simulated. Nothing was sent.';
        if (lead.needs_review && !elsewhere) {
            setReview({ message, sent, done });
            return;
        }
        if (await change(() => replyToLead(workspaceSlug, id, message), elsewhere ? 'Message recorded.' : sent)) done();
    }

    async function suggest() {
        const response = await run(() => draftLeadMessage(workspaceSlug, id), ({ data }) => (data.source === 'claude' ? 'Claude wrote a draft. Check it before you send it.' : 'Your standard text was filled in.'));
        if (response) setDraft({ ...response.data, stamp: Date.now() });
    }

    async function choose(event) {
        const template = event.target.value;
        if (!template) return;
        const response = await run(() => draftFromTemplate(workspaceSlug, id, Number(template)), 'The text was filled in.');
        if (response) setDraft({ ...response.data, stamp: Date.now() });
    }

    async function checkText(event) {
        const body = new FormData(event.currentTarget.form).get('body');
        const response = await run(() => checkLeadEmail(workspaceSlug, id, { subject: draft.subject || null, body }));
        if (response) setCheck(response.data);
    }

    const cancel = (send) => change(() => cancelSend(workspaceSlug, send.id).then(() => ({})), 'Email cancelled.');

    async function remove() {
        const response = await run(() => deleteLead(workspaceSlug, id));
        if (response) onDeleted();
        else setModal(null);
    }

    async function convert() {
        const response = await run(() => convertLead(workspaceSlug, id));
        setModal(null);
        if (!response) return;
        notify(`${response.data.client.name} is now a client.`);
        resource.reload();
        onChanged();
    }

    return (
        <Drawer
            title={lead?.company || 'Lead'}
            subtitle={lead ? [lead.contact_name, lead.website].filter(Boolean).join(' · ') : null}
            busy={busy}
            onClose={onClose}
            footer={lead ? (
                <div className="drawer-actions">
                    {can('sales.leads.convert') && !lead.client ? <Button icon={UserCheck} variant="accent" onClick={() => setModal('convert')} disabled={busy}>Convert to client</Button> : null}
                    {editable ? <Button icon={Pencil} variant="secondary" onClick={() => setModal('edit')} disabled={busy}>Edit</Button> : null}
                    {can('sales.leads.delete') ? <Button icon={Trash2} variant="danger" onClick={() => setModal('delete')} disabled={busy}>Delete</Button> : null}
                </div>
            ) : null}
        >
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading lead">
                {() => (
                    <div className="form-stack">
                        {editable ? (
                            <Select label="Status" value={lead.status} onChange={(event) => { const status = event.target.value; change(() => updateLead(workspaceSlug, id, { status }), 'Status updated.'); }} disabled={busy} options={choices.statuses} />
                        ) : <Badge status={lead.status}>{lead.status_label}</Badge>}
                        {lead.client ? <p className="notice notice-info">Converted to {lead.client.slug ? <a className="link" href={`/${workspaceSlug}/clients/${lead.client.slug}`}>{lead.client.name}</a> : lead.client.name}. New emails go through the client outbox.</p> : null}
                        {lead.email_problem ? <p className="notice notice-warning">{lead.email_problem === 'hard' ? `Email to ${lead.email} came back. Find another address and change it under Edit.` : `An email to ${lead.email} came back once. If it happens again, the address is blocked.`}</p> : null}
                        {lead.email_unconfirmed && !lead.client ? (
                            <div className="notice notice-warning between-row">
                                <span>Nobody recorded where {lead.email} came from. No first email or follow-up leaves until a person confirms it.</span>
                                {editable ? <Button icon={BadgeCheck} variant="secondary" onClick={() => setModal('source')} disabled={busy}>Confirm address</Button> : null}
                            </div>
                        ) : null}
                        <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Lead sections" />
                        <TabPanel tab={tab}>
                            {tab === 'Messages' ? (
                                <div className="form-stack">
                                    <ul className="message-list">
                                        {lead.messages.map((message) => (
                                            <li key={message.id} className={message.direction === 'out' ? 'is-out' : undefined}>
                                                <p className="preserve-lines">{message.body}</p>
                                                <FileLinks files={message.files} />
                                                <small>{message.direction === 'out' ? message.by || 'Us' : lead.contact_name || lead.company} · {formatDateTime(message.at)}{{ external: ' · Sent elsewhere', simulated: ' · Not sent' }[message.delivery]}</small>
                                                {message.delivery === 'simulated' ? <div><Badge status="simulated">Simulated</Badge></div> : null}
                                            </li>
                                        ))}
                                    </ul>
                                    {!lead.messages.length ? <p className="muted">No messages yet.</p> : null}
                                    {lead.sends.length ? (
                                        <div>
                                            <h3 className="card-title">Planned and earlier emails</h3>
                                            <ul className="list">
                                                {lead.sends.map((send) => (
                                                    <li className="list-row" key={send.id}>
                                                        <span>{send.step}. {send.subject}{send.automatic ? <span className="cell-sub">Automatic</span> : null}{send.failure ? <span className="cell-sub">{send.failure}</span> : null}{send.status === 'draft' && !send.failure ? <span className="cell-sub">{lead.needs_review ? 'Waits for approval.' : 'Written after they opened the page. It waits for you.'}</span> : null}{send.approved_by ? <span className="cell-sub">{send.status === 'draft' ? 'Earlier text approved' : 'Approved'} by {send.approved_by}, {formatDateTime(send.approved_at)}</span> : null}</span>
                                                        <span className="inline-actions">
                                                            <Badge status={send.status}>{send.status}</Badge>
                                                            {can('sales.schedule.update') && send.status === 'draft' && lead.needs_review ? <Button icon={BadgeCheck} variant="secondary" disabled={busy} onClick={() => setReview({ send: send.id })}>Review</Button> : null}
                                                            {can('sales.schedule.update') && send.status === 'draft' && !lead.needs_review ? <Button icon={CalendarClock} variant="secondary" disabled={busy} onClick={() => { setDraft({ subject: send.subject, body: send.body, stamp: Date.now() }); setModal('schedule'); }}>Check and schedule</Button> : null}
                                                            {can('sales.schedule.update') && ['draft', 'queued', 'scheduled'].includes(send.status) ? <Button variant="secondary" disabled={busy} onClick={() => cancel(send)}>Cancel</Button> : null}
                                                        </span>
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    ) : null}
                                    {editable ? (
                                        <form className="form-stack" onSubmit={reply}>
                                            {!lead.email && lead.contact_form_url ? <p className="notice notice-info">There is no email address. Copy the text into their <a className="link" href={lead.contact_form_url} target="_blank" rel="noopener noreferrer">contact form</a>, then record it here.</p> : null}
                                            {templates.data?.templates.length ? <Select key={`template-${draft.stamp}`} label="Start from a text" defaultValue="" onChange={choose} disabled={busy} options={[{ value: '', label: 'Choose a text' }, ...templates.data.templates.map((item) => ({ value: item.id, label: item.name }))]} /> : null}
                                            {lead.may_name.length ? <p className="field-hint">Clients in this industry you may name: {lead.may_name.join(', ')}.</p> : null}
                                            {lead.needs_review && lead.proposal && !lead.proposal.is_public && draft.body.includes(lead.proposal.url) ? <p className="field-hint">The page in this text is private until somebody approves the email. Make it visible yourself before you send the text another way.</p> : null}
                                            <Textarea key={draft.stamp} name="body" label="Message" rows={draft.body ? 9 : 4} defaultValue={draft.body} onChange={() => setCheck(null)} />
                                            {check ? (
                                                <div className={`notice notice-${check.blocking.length ? 'error' : check.advice.length ? 'warning' : 'success'}`} role="status">
                                                    {check.blocking.length || check.advice.length ? <ul className="plain-list">{[...check.blocking, ...check.advice].map((item) => <li key={item}>{item}</li>)}</ul> : 'No problems found. Read it once more yourself.'}
                                                </div>
                                            ) : null}
                                            <FilesInput />
                                            <Checkbox name="sent_elsewhere" key={`elsewhere-${draft.stamp}`} defaultChecked={!lead.email}>I already sent this myself. Only record it.</Checkbox>
                                            <div className="inline-actions">
                                                <Button type="submit" icon={Send} loading={busy}>{lead.needs_review ? 'Review and send, or record' : 'Send or record'}</Button>
                                                <Button icon={Sparkles} variant="secondary" onClick={suggest} disabled={busy}>{choices.claude ? 'Draft with Claude' : 'Use our standard text'}</Button>
                                                <Button icon={ListChecks} variant="secondary" onClick={checkText} disabled={busy}>Check this email</Button>
                                                {draft.body && !lead.email ? <Button icon={Copy} variant="secondary" onClick={() => navigator.clipboard?.writeText(draft.body).then(() => notify('Copied.'))}>Copy</Button> : null}
                                                {can('sales.schedule.update') && !lead.client ? <Button variant="secondary" onClick={() => setModal('schedule')} disabled={busy}>Schedule an email</Button> : null}
                                            </div>
                                        </form>
                                    ) : null}
                                </div>
                            ) : null}
                            {tab === 'Details' ? (
                                <DetailList single items={[
                                    { label: 'Email', value: lead.email || 'Not set' },
                                    lead.email && { label: 'Source of the address', value: <>{lead.email_source_label || 'Unknown'}{lead.email_source_note ? `: ${lead.email_source_note}` : ''}{lead.email_source_at ? <span className="cell-sub">{formatDateTime(lead.email_source_at)}{lead.email_source_by ? ` · ${lead.email_source_by}` : ''}</span> : null}</> },
                                    { label: 'Contact form', value: lead.contact_form_url ? <a className="link" href={lead.contact_form_url} target="_blank" rel="noopener noreferrer">{lead.contact_form_url}</a> : 'Not set' },
                                    { label: 'Phone', value: lead.phone || 'Not set' },
                                    { label: 'Location', value: [lead.city, lead.country].filter(Boolean).join(', ') || 'Not set' },
                                    { label: 'Industry', value: lead.industry || 'Not set' },
                                    { label: 'Sales type', value: lead.type || 'Not set' },
                                    { label: 'Owner', value: lead.owner || 'Unassigned' },
                                    { label: 'Monthly value', value: formatMoney(lead.monthly_value) },
                                    { label: 'Priority', value: lead.tier ? `Tier ${lead.tier}, score ${lead.priority_score}` : 'Not set' },
                                    { label: 'Organic traffic', value: lead.organic_traffic === null ? 'Unknown' : formatNumber(lead.organic_traffic) },
                                    { label: 'Organic keywords', value: lead.organic_keywords === null ? 'Unknown' : formatNumber(lead.organic_keywords) },
                                    { label: 'Keyword gap', value: lead.keyword_gap === null ? 'Unknown' : formatNumber(lead.keyword_gap) },
                                    ...Object.entries(lead.extra).map(([label, value]) => ({ label, value: String(value) })),
                                    lead.admitted && { label: 'Added after a check', value: <>{lead.admitted.reason}<span className="cell-sub">{formatDateTime(lead.admitted.at)} · {lead.admitted.name}</span></>, block: true },
                                    lead.notes && { label: 'Notes', value: <span className="preserve-lines">{lead.notes}</span>, block: true },
                                ]} />
                            ) : null}
                            {tab === 'Proposal' ? <LeadProposal lead={lead} busy={busy} change={change} /> : null}
                        </TabPanel>
                    </div>
                )}
            </Resource>
            {modal === 'edit' ? (
                <FormModal
                    title="Edit lead"
                    wide
                    fields={[checks.reason, ...leadFields(lead, choices)]}
                    before={checks.notice}
                    onClose={closeEdit}
                    onSubmit={async (values) => {
                        const response = await checks.guard(() => updateLead(workspaceSlug, id, values));
                        resource.setData(response.data);
                        closeEdit();
                        notify('Lead updated.');
                        onChanged();
                    }}
                />
            ) : null}
            {modal === 'source' ? (
                <FormModal
                    title="Confirm this address"
                    description={`Where did we get ${lead.email}? Your name and today's date are kept with the answer.`}
                    fields={[
                        { name: 'email_source', label: 'Source', type: 'select', value: '', options: [{ value: '', label: 'Choose a source' }, ...choices.email_sources] },
                        { name: 'email_source_note', label: 'Details', icon: FileText, value: '', maxLength: 200, placeholder: 'For example: name of the list' },
                    ]}
                    submitLabel="Confirm address"
                    onClose={() => setModal(null)}
                    onSubmit={async (values) => {
                        // Sent even when empty, so the portal says that it is missing.
                        const response = await updateLead(workspaceSlug, id, { ...values, confirm_email: true });
                        resource.setData(response.data);
                        setModal(null);
                        notify('Address confirmed.');
                        onChanged();
                    }}
                />
            ) : null}
            {modal === 'schedule' ? (
                <FormModal
                    title="Schedule an email"
                    description="It joins the schedule, inside sending hours and the daily limit. During a pause it waits. Our postal address and an unsubscribe link are added."
                    fields={[{ name: 'subject', label: 'Subject', value: draft.subject, required: true }, { name: 'body', label: 'Email', type: 'textarea', rows: 9, value: draft.body }]}
                    submitLabel={lead.needs_review ? 'Continue to review' : 'Add to schedule'}
                    onClose={() => setModal(null)}
                    onSubmit={async (values) => {
                        const response = await scheduleLeadEmail(workspaceSlug, id, values);
                        resource.setData(response.data);
                        setModal(null);
                        setDraft({ body: '', subject: '', stamp: Date.now() });
                        const waiting = response.data.needs_review ? response.data.sends.filter((send) => send.status === 'draft').pop() : null;
                        notify(waiting ? 'Saved. It leaves after somebody approves it.' : 'Added to the schedule.');
                        if (waiting) setReview({ send: waiting.id });
                        onChanged();
                    }}
                />
            ) : null}
            {review?.send ? (
                <EmailReview
                    load={() => getSendReview(workspaceSlug, review.send)}
                    rewrite={(values) => rewriteSend(workspaceSlug, review.send, values)}
                    approve={async (approved) => {
                        await approveSend(workspaceSlug, review.send, approved);
                        setReview(null);
                        notify('Approved. The email is in the schedule.');
                        resource.reload();
                        onChanged();
                    }}
                    onClose={() => { setReview(null); resource.reload(); }}
                />
            ) : null}
            {review?.message ? (
                <EmailReview
                    load={() => reviewLeadText(workspaceSlug, id, review.message.body)}
                    files={review.message.files.map((file) => file.name)}
                    approveLabel="Approve and send now"
                    approve={async (approved) => {
                        const response = await replyToLead(workspaceSlug, id, { ...review.message, approved });
                        resource.setData(response.data);
                        review.done();
                        setReview(null);
                        notify(review.sent);
                        onChanged();
                    }}
                    onClose={() => setReview(null)}
                />
            ) : null}
            {modal === 'convert' ? <ConfirmDialog title={`Make ${lead.company} a client?`} description="This creates a client with these details and tells the Admins. Its messages and files go with it. Prices are added later by an Admin." confirmLabel="Create client" variant="primary" loading={busy} onCancel={() => setModal(null)} onConfirm={convert} /> : null}
            {modal === 'delete' ? <ConfirmDialog title={`Delete ${lead.company}?`} description="The lead, its messages and its proposal page are removed permanently." confirmLabel="Delete lead" loading={busy} onCancel={() => setModal(null)} onConfirm={remove} /> : null}
        </Drawer>
    );
}
