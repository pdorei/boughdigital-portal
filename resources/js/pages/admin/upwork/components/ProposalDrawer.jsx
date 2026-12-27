import React, { useEffect, useState } from 'react';
import { Check, CircleHelp, Copy, DollarSign, Download, ExternalLink, Save, Send, UserPlus, X } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Drawer from '@/components/ui/Drawer';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Modal from '@/components/ui/Modal';
import Input from '@/components/forms/Input';
import Textarea from '@/components/forms/Textarea';
import {
    addUpworkLead,
    applyUpworkProposal,
    approveUpworkProposal,
    getUpworkProposal,
    markUpworkProposalSent,
    rejectUpworkProposal,
    requestUpworkApplyToken,
    resolveUpworkSubmission,
    updateUpworkProposal,
} from '@/api/upwork';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import JobFacts from '@/pages/admin/upwork/components/JobFacts';
import ProposalActivity from '@/pages/admin/upwork/components/ProposalActivity';
import WorkspaceSelect from '@/pages/admin/upwork/components/WorkspaceSelect';
import { copyText, proposalClipboardText, statusLabel, wordCount } from '@/pages/admin/upwork/utils';

function draftFrom(proposal) {
    return {
        bid_amount: proposal.bid_amount ?? '',
        cover_letter: proposal.cover_letter || '',
        screening_answers: (proposal.screening_answers || []).map((item) => ({ question: item.question, answer: item.answer || '' })),
    };
}

function isDirty(proposal, draft) {
    return JSON.stringify(draftFrom(proposal)) !== JSON.stringify({ ...draft, bid_amount: draft.bid_amount === '' ? '' : Number(draft.bid_amount) });
}

function connectsBalance({ balance, source }) {
    if (balance === null) return 'Not known. Enter it in Search settings.';

    return `${balance} ${source === 'upwork' ? '(from Upwork, just now)' : '(typed in Search settings)'}`;
}

function connectsAfter({ balance, daily_limit: limit, used_today: used }, cost) {
    if (cost === '') return 'Open the job on Upwork and enter the number shown there. The Upwork API does not tell it.';

    return [
        balance === null ? null : `Balance after sending: ${balance - Number(cost)}.`,
        limit ? `Used today after sending: ${used + Number(cost)} of ${limit}.` : null,
    ].filter(Boolean).join(' ') || undefined;
}

/**
 * Review and act on one proposal. Two ways to send an approved proposal:
 * - "Copy all and open in Upwork" copies the text and opens the job so a person
 *   can paste and send it, then records that it was sent.
 * - "Send to Upwork" (only when Apply is enabled in Upwork settings) asks the
 *   server for a single-use token, shows exactly what will be sent, and submits
 *   only after the person confirms. The server re-checks everything.
 *
 * When Upwork's answer was unclear (status "submission_unknown") sending is
 * blocked: the person checks the job on Upwork and records "It was sent" or
 * "It wasn't sent". Editing an approved proposal returns it to Pending.
 */
export default function ProposalDrawer({ proposalId, onClose, onChanged }) {
    const { options } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const [proposal, setProposal] = useState(null);
    const [draft, setDraft] = useState(null);
    const [loadError, setLoadError] = useState(null);
    const [errors, setErrors] = useState({});
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(null);
    const [rejecting, setRejecting] = useState(false);
    const [rejectReason, setRejectReason] = useState('');
    const [askSent, setAskSent] = useState(false);
    const [connects, setConnects] = useState('');
    const [copied, setCopied] = useState(false);
    const [askApprove, setAskApprove] = useState(false);
    const [ticket, setTicket] = useState(null);
    // 'sent' or 'not_sent' while the outcome dialog is open.
    const [resolving, setResolving] = useState(null);
    const [askLead, setAskLead] = useState(false);
    const [leadWorkspace, setLeadWorkspace] = useState(null);

    useEffect(() => {
        getUpworkProposal(proposalId)
            .then((response) => {
                setProposal(response.data);
                setDraft(draftFrom(response.data));
            })
            .catch((apiError) => setLoadError(apiError.message));
    }, [proposalId]);

    function apply(response) {
        setProposal(response.data);
        setDraft(draftFrom(response.data));
        setErrors({});
        setError(null);
        onChanged?.(response.data, response.message);
    }

    async function run(name, action) {
        setBusy(name);
        setError(null);
        try {
            return await action();
        } catch (apiError) {
            setErrors(apiError.errors || {});
            setError(apiError.message);

            return null;
        } finally {
            setBusy(null);
        }
    }

    function payload() {
        return {
            bid_amount: draft.bid_amount === '' ? null : Number(draft.bid_amount),
            cover_letter: draft.cover_letter,
            screening_answers: draft.screening_answers,
        };
    }

    const save = () => run('save', async () => {
        const response = await updateUpworkProposal(proposal.id, payload());
        apply(response);

        return response;
    });

    const approve = () => run('approve', async () => {
        if (isDirty(proposal, draft)) {
            await updateUpworkProposal(proposal.id, payload());
        }
        apply(await approveUpworkProposal(proposal.id));
        setAskApprove(false);
    });

    const reload = async () => {
        try {
            const response = await getUpworkProposal(proposal.id);
            setProposal(response.data);
            setDraft(draftFrom(response.data));
            onChanged?.(response.data, null);
        } catch {
            // Keep the current view; the error that triggered the reload is already shown.
        }
    };

    const requestSend = () => run('token', async () => {
        setTicket((await requestUpworkApplyToken(proposal.id)).data);
        setConnects('');
        setErrors({});
    });

    const send = async () => {
        setBusy('send');
        setError(null);
        try {
            apply(await applyUpworkProposal(proposal.id, ticket.token, connects === '' ? null : Number(connects)));
            setTicket(null);
        } catch (apiError) {
            setErrors(apiError.errors || {});
            // Refused because of the Connects: nothing was sent and the confirmation is still good.
            if (apiError.errors?.connects) return;
            // The token is single-use: another send always asks for a new one.
            setTicket(null);
            setError(apiError.message);
            if (apiError.payload?.data) {
                setProposal(apiError.payload.data);
                setDraft(draftFrom(apiError.payload.data));
                onChanged?.(apiError.payload.data, null);
            } else {
                await reload();
            }
        } finally {
            setBusy(null);
        }
    };

    const resolve = () => run('resolve', async () => {
        const sent = resolving === 'sent';
        apply(await resolveUpworkSubmission(proposal.id, sent, sent && connects !== '' ? Number(connects) : null));
        setResolving(null);
        setConnects('');
    });

    const reject = () => run('reject', async () => {
        apply(await rejectUpworkProposal(proposal.id, rejectReason.trim() || null));
        setRejecting(false);
    });

    const addLead = () => run('lead', async () => {
        const response = await addUpworkLead(proposal.id, leadWorkspace);
        // Only the lead is new: text that is being edited stays.
        setProposal(response.data);
        setErrors({});
        setAskLead(false);
        onChanged?.(response.data, response.message);
    });

    const copyAndOpen = () => run('copy', async () => {
        const ok = await copyText(proposalClipboardText(proposal));
        setCopied(ok);
        if (!ok) setError('Could not copy to the clipboard. Select the text and copy it manually.');
        window.open(proposal.job.url, '_blank', 'noopener,noreferrer');
        setAskSent(true);
    });

    const markSent = () => run('sent', async () => {
        apply(await markUpworkProposalSent(proposal.id, connects === '' ? null : Number(connects)));
        setAskSent(false);
    });

    const can = proposal?.can || {};
    const dirty = proposal && draft ? isDirty(proposal, draft) : false;
    const words = wordCount(draft?.cover_letter);

    return (
        <Drawer
            title={proposal?.job?.title || 'Proposal'}
            subtitle={proposal ? <Badge status={proposal.status}>{statusLabel(options, 'upwork_proposal_statuses', proposal.status)}</Badge> : null}
            onClose={onClose}
            busy={Boolean(busy)}
            footer={proposal ? (
                <div className="drawer-actions">
                    {can.edit ? <Button variant="secondary" icon={Save} onClick={save} disabled={!dirty || Boolean(busy)}>{busy === 'save' ? 'Saving...' : 'Save changes'}</Button> : null}
                    {can.approve ? <Button icon={Check} onClick={() => setAskApprove(true)} disabled={Boolean(busy)}>{busy === 'approve' ? 'Approving...' : dirty ? 'Save and approve' : 'Approve'}</Button> : null}
                    {can.apply ? <Button icon={Send} onClick={requestSend} disabled={Boolean(busy) || dirty || Boolean(proposal.apply_blocked_reason)} title={proposal.apply_blocked_reason || undefined}>{busy === 'token' ? 'Checking...' : 'Send to Upwork'}</Button> : null}
                    {can.resolve ? <Button icon={Check} onClick={() => setResolving('sent')} disabled={Boolean(busy)}>It was sent</Button> : null}
                    {can.resolve ? <Button variant="secondary" icon={X} onClick={() => setResolving('not_sent')} disabled={Boolean(busy)}>It wasn&apos;t sent</Button> : null}
                    {can.send ? <Button variant={can.apply ? 'secondary' : 'primary'} icon={Copy} onClick={copyAndOpen} disabled={Boolean(busy) || dirty}>Copy all and open in Upwork</Button> : null}
                    {can.reject ? <Button variant="danger" icon={X} onClick={() => setRejecting(true)} disabled={Boolean(busy)}>Reject</Button> : null}
                </div>
            ) : null}
        >
            {loadError ? <ErrorState title="Could not load the proposal" copy={loadError} /> : null}
            {!proposal && !loadError ? <LoadingState label="Loading proposal" variant="lines" /> : null}
            {proposal && draft ? (
                <div className="drawer-sections">
                    {error ? <div className="notice notice-error" role="alert">{error}</div> : null}
                    {copied && can.send ? <div className="notice notice-info" role="status">Copied. Paste it into Upwork, send it, then confirm below.</div> : null}
                    {proposal.quality_flags?.length ? (
                        <div className="notice notice-warning">
                            <strong>Check before sending</strong>
                            <ul className="flag-list">{proposal.quality_flags.map((flag) => <li key={flag}>{flag}</li>)}</ul>
                        </div>
                    ) : null}
                    {proposal.status === 'submission_unknown' ? (
                        <div className="notice notice-warning" role="status">
                            <strong><CircleHelp size={16} aria-hidden="true" /> Upwork may already have this proposal.</strong>
                            <p>{proposal.submission_error || 'We couldn\'t confirm whether Upwork received it.'}</p>
                            <p>
                                Sending is blocked until you check.{' '}
                                {proposal.client_url ? <a className="strong-link" href={proposal.client_url} target="_blank" rel="noopener noreferrer">Open the job on Upwork <ExternalLink size={14} aria-hidden="true" /></a> : null}
                                {proposal.upwork_proposal_id ? ` Upwork proposal ID: ${proposal.upwork_proposal_id}.` : ''}
                            </p>
                            <p>Then choose <strong>It was sent</strong> or <strong>It wasn&apos;t sent</strong> below.</p>
                        </div>
                    ) : proposal.submission_error ? (
                        <div className="notice notice-warning" role="status"><strong>The last send to Upwork did not go through.</strong> {proposal.submission_error}</div>
                    ) : null}
                    {can.apply && proposal.apply_blocked_reason ? (
                        <div className="notice notice-info" role="status"><strong>Send to Upwork is not available.</strong> {proposal.apply_blocked_reason}{can.send ? ' Copy all and open in Upwork still works.' : ''}</div>
                    ) : null}
                    {proposal.status === 'approved' && dirty ? <p className="field-hint" role="status">Saving changes returns this proposal to Pending; approve it again before sending.</p> : null}
                    {proposal.status === 'submitting' ? <div className="notice notice-info" role="status">Sending to Upwork. Refresh in a moment.</div> : null}
                    {can.send && dirty ? <p className="field-hint">Save your changes before copying or sending.</p> : null}

                    <JobFacts job={proposal.job} />
                    {proposal.job.latest_decision?.reason ? (
                        <section className="drawer-section">
                            <h3>Why it fits</h3>
                            <p>{proposal.job.latest_decision.reason}</p>
                        </section>
                    ) : null}

                    <section className="drawer-section">
                        <h3>Proposal</h3>
                        <dl className="job-facts">
                            <div><dt>Bid type</dt><dd>{statusLabel(options, 'upwork_job_types', proposal.bid_type)}</dd></div>
                            <div><dt>Upwork job type</dt><dd>{proposal.proposal_type ? statusLabel(options, 'upwork_job_types', proposal.proposal_type) : 'Not confirmed by Upwork'}</dd></div>
                            {proposal.client_url ? <div><dt>Job link</dt><dd><a className="strong-link" href={proposal.client_url} target="_blank" rel="noopener noreferrer">Open on Upwork</a></dd></div> : null}
                            {proposal.upwork_proposal_id ? <div><dt>Upwork proposal ID</dt><dd>{proposal.upwork_proposal_id}</dd></div> : null}
                            <div><dt>Send at</dt><dd>{formatDateTime(proposal.target_send_at, 'Any time')}</dd></div>
                            <div><dt>Expires</dt><dd>{formatDateTime(proposal.expires_at, 'No expiry')}</dd></div>
                            {proposal.sent_at ? <div><dt>Sent</dt><dd>{formatDateTime(proposal.sent_at)}{proposal.connects_spent ? ` · ${proposal.connects_spent} Connects` : ''}</dd></div> : null}
                            {proposal.approved_by ? <div><dt>Approved by</dt><dd>{proposal.approved_by.name}, {formatDateTime(proposal.approved_at)}</dd></div> : null}
                            {proposal.rejection_reason ? <div><dt>Rejected because</dt><dd>{proposal.rejection_reason}</dd></div> : null}
                        </dl>
                        <Input
                            icon={DollarSign}
                            type="number"
                            min="1"
                            step="0.01"
                            label={proposal.bid_type === 'hourly' ? 'Bid (per hour)' : 'Bid (fixed price)'}
                            value={draft.bid_amount}
                            disabled={!can.edit}
                            onChange={(event) => setDraft({ ...draft, bid_amount: event.target.value })}
                            error={errors.bid_amount?.[0]}
                        />
                        <Textarea
                            label="Cover letter"
                            rows={12}
                            value={draft.cover_letter}
                            disabled={!can.edit}
                            onChange={(event) => setDraft({ ...draft, cover_letter: event.target.value })}
                            hint={`${words} words (target 150 to 220)${proposal.edited ? ' · Edited' : ''}`}
                            error={errors.cover_letter?.[0]}
                        />
                        {draft.screening_answers.map((item, index) => (
                            <Textarea
                                key={item.question}
                                label={item.question}
                                rows={4}
                                value={item.answer}
                                disabled={!can.edit}
                                onChange={(event) => setDraft({
                                    ...draft,
                                    screening_answers: draft.screening_answers.map((answer, position) => (position === index ? { ...answer, answer: event.target.value } : answer)),
                                })}
                                error={errors[`screening_answers.${index}.answer`]?.[0] || (index === 0 ? errors.screening_answers?.[0] : undefined)}
                            />
                        ))}
                        {errors.status?.[0] ? <div className="field-error">{errors.status[0]}</div> : null}
                    </section>

                    {proposal.activity ? <ProposalActivity proposalId={proposal.id} activity={proposal.activity} /> : null}

                    {proposal.lead || can.add_lead ? (
                        <section className="drawer-section">
                            <h3>Lead</h3>
                            {proposal.lead ? (
                                <p>In the leads of <a className="strong-link" href={`/${proposal.lead.workspace.slug}/sales`}>{proposal.lead.workspace.name}</a>. Status: {proposal.lead.status}. Move it there when the client replies or hires you.</p>
                            ) : (
                                <>
                                    <p className="field-hint">Count this job with the other sales of a workspace.</p>
                                    <Button variant="secondary" icon={UserPlus} onClick={() => setAskLead(true)} disabled={Boolean(busy)}>Add to leads</Button>
                                </>
                            )}
                        </section>
                    ) : null}

                    {proposal.samples?.length ? (
                        <section className="drawer-section">
                            <h3>Samples to attach</h3>
                            <p className="field-hint">Claude was given these client-safe samples. Attach the ones you mention when you send it in Upwork.</p>
                            <ul className="plain-list">
                                {proposal.samples.map((sample) => (
                                    <li key={sample.id}>
                                        <strong>{sample.title}</strong> ({sample.format_label}){sample.result ? `: ${sample.result}` : ''}{' '}
                                        {sample.url ? <a className="strong-link" href={sample.url} target="_blank" rel="noopener noreferrer">Open link <ExternalLink size={14} aria-hidden="true" /></a> : null}{' '}
                                        {sample.download_url ? <a className="strong-link" href={sample.download_url}>Download <Download size={14} aria-hidden="true" /></a> : null}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null}
                </div>
            ) : null}

            {rejecting ? (
                <Modal
                    title="Reject this proposal?"
                    description="The proposal and job are kept for tuning the rules; they just stop showing as open."
                    onClose={() => setRejecting(false)}
                    busy={busy === 'reject'}
                    role="alertdialog"
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setRejecting(false)} disabled={busy === 'reject'}>Cancel</Button>
                            <Button variant="danger" onClick={reject} disabled={busy === 'reject'}>{busy === 'reject' ? 'Rejecting...' : 'Reject proposal'}</Button>
                        </>
                    )}
                >
                    <Textarea label="Reason (optional)" rows={3} value={rejectReason} onChange={(event) => setRejectReason(event.target.value)} error={errors.reason?.[0]} />
                </Modal>
            ) : null}

            {askLead ? (
                <Modal
                    title="Add to leads"
                    description="The workspace sees the job title, the job link and the client's country. It never sees the cover letter, the bid or the answers."
                    onClose={() => setAskLead(false)}
                    busy={busy === 'lead'}
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setAskLead(false)} disabled={busy === 'lead'}>Cancel</Button>
                            <Button icon={UserPlus} onClick={addLead} disabled={!leadWorkspace || busy === 'lead'}>{busy === 'lead' ? 'Adding...' : 'Add to leads'}</Button>
                        </>
                    )}
                >
                    <WorkspaceSelect value={leadWorkspace} onChange={setLeadWorkspace} error={errors.workspace_id?.[0]} />
                </Modal>
            ) : null}

            {askApprove ? (
                <Modal
                    title="Approve this proposal?"
                    description={dirty ? 'Your changes are saved first. Approving marks it ready to send; nothing is sent yet.' : 'Approving marks it ready to send; nothing is sent yet.'}
                    onClose={() => setAskApprove(false)}
                    busy={busy === 'approve'}
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setAskApprove(false)} disabled={busy === 'approve'}>Cancel</Button>
                            <Button icon={Check} onClick={approve} disabled={busy === 'approve'}>{busy === 'approve' ? 'Approving...' : 'Approve'}</Button>
                        </>
                    )}
                >
                    <p>Bid: {draft?.bid_amount === '' ? 'not set' : `$${Number(draft?.bid_amount).toFixed(2)}`}{proposal?.bid_type === 'hourly' ? ' per hour' : ''} · {words} words</p>
                </Modal>
            ) : null}

            {ticket ? (
                <Modal
                    title="Send this proposal to Upwork?"
                    description="This submits the proposal from your Upwork account now. It cannot be undone or edited from here."
                    onClose={() => setTicket(null)}
                    busy={busy === 'send'}
                    role="alertdialog"
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setTicket(null)} disabled={busy === 'send'}>Cancel</Button>
                            <Button icon={Send} onClick={send} disabled={busy === 'send' || connects === ''}>{busy === 'send' ? 'Sending...' : 'Send to Upwork'}</Button>
                        </>
                    )}
                >
                    <dl className="job-facts">
                        <div><dt>Job</dt><dd>{ticket.summary.job_title}</dd></div>
                        {ticket.summary.client_url ? (
                            <div><dt>Job link</dt><dd><a className="strong-link" href={ticket.summary.client_url} target="_blank" rel="noopener noreferrer">Open on Upwork <ExternalLink size={14} aria-hidden="true" /></a></dd></div>
                        ) : null}
                        <div><dt>Job type</dt><dd>{statusLabel(options, 'upwork_job_types', ticket.summary.proposal_type)}</dd></div>
                        <div><dt>Bid</dt><dd>{`$${Number(ticket.summary.bid_amount).toFixed(2)}`}{ticket.summary.proposal_type === 'hourly' ? ' per hour' : ' fixed price'}</dd></div>
                        <div><dt>Screening answers</dt><dd>{ticket.summary.screening_answers}</dd></div>
                        <div><dt>Sent as</dt><dd>{ticket.summary.sends_as} (freelancer, no boost)</dd></div>
                        <div><dt>Connects balance</dt><dd>{connectsBalance(ticket.summary.connects)}</dd></div>
                        <div><dt>Connects used today</dt><dd>{ticket.summary.connects.used_today}{ticket.summary.connects.daily_limit ? ` of ${ticket.summary.connects.daily_limit}` : ' (no daily limit)'}</dd></div>
                        <div><dt>Confirm before</dt><dd>{formatDateTime(ticket.expires_at)}</dd></div>
                    </dl>
                    <Input
                        type="number"
                        min="0"
                        required
                        label="Connects this job costs"
                        hint={connectsAfter(ticket.summary.connects, connects)}
                        value={connects}
                        onChange={(event) => setConnects(event.target.value)}
                        error={errors.connects?.[0]}
                    />
                    <section className="drawer-section" aria-label="What will be sent">
                        <h3>Cover letter</h3>
                        <p className="confirm-text">{ticket.summary.cover_letter}</p>
                        {(ticket.summary.answers || []).map((item) => (
                            <div key={item.question}>
                                <h3>{item.question}</h3>
                                <p className="confirm-text">{item.answer}</p>
                            </div>
                        ))}
                    </section>
                    <p className="field-hint">This is exactly what will be sent.</p>
                </Modal>
            ) : null}

            {resolving ? (
                <Modal
                    title={resolving === 'sent' ? 'Upwork has this proposal?' : 'Upwork does not have this proposal?'}
                    description={resolving === 'sent'
                        ? 'Only confirm after you have seen the proposal on the job in Upwork.'
                        : 'Only confirm after you have checked the job in Upwork. The proposal goes back to Approved and can be sent again.'}
                    onClose={() => setResolving(null)}
                    busy={busy === 'resolve'}
                    role="alertdialog"
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setResolving(null)} disabled={busy === 'resolve'}>Cancel</Button>
                            <Button icon={Check} onClick={resolve} disabled={busy === 'resolve'}>{busy === 'resolve' ? 'Saving...' : (resolving === 'sent' ? 'Yes, it was sent' : 'Yes, it wasn\'t sent')}</Button>
                        </>
                    )}
                >
                    {resolving === 'sent' ? (
                        <Input
                            type="number"
                            min="0"
                            label="Connects spent (optional)"
                            placeholder={proposal.connects_spent === null ? undefined : `${proposal.connects_spent}, as entered before sending`}
                            value={connects}
                            onChange={(event) => setConnects(event.target.value)}
                            error={errors.connects_spent?.[0]}
                        />
                    ) : null}
                </Modal>
            ) : null}

            {askSent ? (
                <Modal
                    title="Did you send it?"
                    description="Only confirm once the proposal has been submitted in Upwork."
                    onClose={() => setAskSent(false)}
                    busy={busy === 'sent'}
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setAskSent(false)} disabled={busy === 'sent'}>Not yet</Button>
                            <Button icon={Check} onClick={markSent} disabled={busy === 'sent'}>{busy === 'sent' ? 'Saving...' : 'Yes, mark as sent'}</Button>
                        </>
                    )}
                >
                    <Input
                        type="number"
                        min="0"
                        label="Connects spent (optional)"
                        value={connects}
                        onChange={(event) => setConnects(event.target.value)}
                        error={errors.connects_spent?.[0]}
                    />
                </Modal>
            ) : null}
        </Drawer>
    );
}
