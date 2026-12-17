import React, { useEffect, useRef, useState } from 'react';
import { Check, CircleSlash, Copy, DollarSign, ExternalLink, Save, Send, X } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Drawer from '@/components/ui/Drawer';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Modal from '@/components/ui/Modal';
import Input from '@/components/forms/Input';
import Textarea from '@/components/forms/Textarea';
import {
    approveUpworkProposal,
    getUpworkProposal,
    markUpworkProposalNotSent,
    markUpworkProposalSent,
    rejectUpworkProposal,
    submitUpworkProposal,
    updateUpworkProposal,
} from '@/api/upwork';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import JobFacts from '@/pages/admin/upwork/components/JobFacts';
import { bidLabel, copyText, proposalClipboardText, statusLabel, wordCount } from '@/pages/admin/upwork/utils';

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

const POLL_MS = 5000;

function SessionLink({ url, children = 'Open the Claude session' }) {
    if (!url) return null;

    return <a className="strong-link" href={url} target="_blank" rel="noopener noreferrer">{children} <ExternalLink size={13} aria-hidden="true" /></a>;
}

/**
 * Where a submission through Claude stands, with what to do next.
 */
function SubmissionStatus({ proposal, formatDateTime }) {
    const submission = proposal.submission || {};

    if (proposal.status === 'submitting') {
        return (
            <div className="notice notice-info submission-status" role="status">
                <strong>Submitting via Claude...</strong>
                <span>Started {formatDateTime(submission.started_at)}. If there is no result by {formatDateTime(submission.token_expires_at)}, the result becomes unknown.</span>
                {submission.error ? <span>{submission.error}</span> : null}
                <SessionLink url={submission.claude_session_url} />
            </div>
        );
    }

    if (proposal.status === 'needs_confirmation') {
        return (
            <div className="notice notice-warning submission-status" role="alert">
                <strong>Open the Claude session to confirm.</strong>
                <span>The apply task needs a person to confirm on Upwork. Then check Upwork and record what happened with the buttons below.</span>
                {submission.error ? <span>{submission.error}</span> : null}
                <SessionLink url={submission.claude_session_url} />
            </div>
        );
    }

    if (proposal.status === 'submission_unknown') {
        return (
            <div className="notice notice-error submission-status" role="alert">
                <strong>Unknown: check Upwork before retrying.</strong>
                <span>The apply task did not report back in time. It may or may not have been sent. Check the job on Upwork, then mark it as sent or failed.</span>
                <SessionLink url={submission.claude_session_url} />
            </div>
        );
    }

    if (proposal.status === 'failed') {
        return (
            <div className="notice notice-error submission-status" role="alert">
                <strong>Submission failed.</strong>
                {submission.error ? <span>{submission.error}</span> : null}
                <span>Apply again, or copy it into Upwork yourself.</span>
                <SessionLink url={submission.claude_session_url} />
            </div>
        );
    }

    if (proposal.status === 'sent' && submission.upwork_proposal_id) {
        return (
            <div className="notice notice-info submission-status" role="status">
                <span>{`Sent through Claude. Upwork proposal ${submission.upwork_proposal_id}${proposal.connects_spent ? `, ${proposal.connects_spent} Connects` : ''}.`}</span>
                <SessionLink url={submission.claude_session_url} />
            </div>
        );
    }

    return null;
}

/**
 * Review and act on one proposal. Nothing here submits to Upwork by itself:
 * "Copy all and open in Upwork" copies the text for a person to paste, and
 * Apply (when switched on) only fires the Claude apply task after the person
 * confirms the exact bid and text in a modal.
 */

export default function ProposalDrawer({ proposalId, onClose, onChanged }) {
    const { options } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const [proposal, setProposal] = useState(null);
    const [applyInfo, setApplyInfo] = useState(null);
    const [confirmApply, setConfirmApply] = useState(false);
    const [askNotSent, setAskNotSent] = useState(false);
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

    useEffect(() => {
        getUpworkProposal(proposalId)
            .then((response) => {
                setProposal(response.data);
                setApplyInfo(response.apply || null);
                setDraft(draftFrom(response.data));
            })
            .catch((apiError) => setLoadError(apiError.message));
    }, [proposalId]);

    // While Claude is submitting, poll until the apply task reports (or the result becomes unknown).
    const onChangedRef = useRef(onChanged);
    onChangedRef.current = onChanged;
    const submitting = proposal?.status === 'submitting';
    useEffect(() => {
        if (!submitting) return undefined;

        const timer = window.setInterval(async () => {
            try {
                const response = await getUpworkProposal(proposalId);
                setApplyInfo(response.apply || null);
                if (response.data.status !== 'submitting') {
                    setProposal(response.data);
                    setDraft(draftFrom(response.data));
                    onChangedRef.current?.(response.data, null);
                }
            } catch {
                // A failed poll is tried again on the next tick.
            }
        }, POLL_MS);

        return () => window.clearInterval(timer);
    }, [submitting, proposalId]);

    function apply(response) {
        setProposal(response.data);
        if (response.apply) setApplyInfo(response.apply);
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
    });

    const reject = () => run('reject', async () => {
        apply(await rejectUpworkProposal(proposal.id, rejectReason.trim() || null));
        setRejecting(false);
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

    const submit = () => run('apply', async () => {
        apply(await submitUpworkProposal(proposal.id));
        setConfirmApply(false);
    });

    const markNotSent = () => run('not-sent', async () => {
        apply(await markUpworkProposalNotSent(proposal.id));
        setAskNotSent(false);
    });

    const can = proposal?.can || {};
    const canApply = Boolean(applyInfo?.enabled && can.apply);
    const afterClaude = ['needs_confirmation', 'submission_unknown'].includes(proposal?.status);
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
                    {can.approve ? <Button icon={Check} onClick={approve} disabled={Boolean(busy)}>{busy === 'approve' ? 'Approving...' : dirty ? 'Save and approve' : 'Approve'}</Button> : null}
                    {canApply ? (
                        <Button icon={Send} onClick={() => setConfirmApply(true)} disabled={Boolean(busy) || dirty || Boolean(applyInfo.blocked_reason)} title={applyInfo.blocked_reason || undefined}>
                            {proposal.status === 'failed' ? 'Apply again' : 'Apply'}
                        </Button>
                    ) : null}
                    {can.send ? <Button variant={canApply ? 'secondary' : 'primary'} icon={Copy} onClick={copyAndOpen} disabled={Boolean(busy) || dirty}>Copy all and open in Upwork</Button> : null}
                    {afterClaude && can.mark_sent ? <Button icon={Check} onClick={() => setAskSent(true)} disabled={Boolean(busy)}>Mark as sent</Button> : null}
                    {can.mark_not_sent ? <Button variant="secondary" icon={CircleSlash} onClick={() => setAskNotSent(true)} disabled={Boolean(busy)}>Mark failed</Button> : null}
                    {can.reject ? <Button variant="danger" icon={X} onClick={() => setRejecting(true)} disabled={Boolean(busy)}>Remove</Button> : null}
                </div>
            ) : null}
        >
            {loadError ? <ErrorState title="Could not load the proposal" copy={loadError} /> : null}
            {!proposal && !loadError ? <LoadingState label="Loading proposal" /> : null}
            {proposal && draft ? (
                <div className="drawer-sections">
                    {error ? <div className="notice notice-error" role="alert">{error}</div> : null}
                    <SubmissionStatus proposal={proposal} formatDateTime={formatDateTime} />
                    {canApply && applyInfo.blocked_reason && !dirty ? <p className="field-hint">Apply is not available: {applyInfo.blocked_reason}</p> : null}
                    {copied && can.send ? <div className="notice notice-info" role="status">Copied. Paste it into Upwork, send it, then confirm below.</div> : null}
                    {proposal.quality_flags?.length ? (
                        <div className="notice notice-warning">
                            <strong>Check before sending</strong>
                            <ul className="flag-list">{proposal.quality_flags.map((flag) => <li key={flag}>{flag}</li>)}</ul>
                        </div>
                    ) : null}
                    {can.send && dirty ? <p className="field-hint">Save your changes before copying or applying.</p> : null}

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
                </div>
            ) : null}

            {rejecting ? (
                <Modal
                    title="Remove this proposal?"
                    description="It is marked as rejected and kept, with its job, for tuning the rules; it just stops showing as open."
                    onClose={() => setRejecting(false)}
                    busy={busy === 'reject'}
                    role="alertdialog"
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setRejecting(false)} disabled={busy === 'reject'}>Cancel</Button>
                            <Button variant="danger" onClick={reject} disabled={busy === 'reject'}>{busy === 'reject' ? 'Removing...' : 'Remove proposal'}</Button>
                        </>
                    )}
                >
                    <Textarea label="Reason (optional)" rows={3} value={rejectReason} onChange={(event) => setRejectReason(event.target.value)} error={errors.reason?.[0]} />
                </Modal>
            ) : null}

            {confirmApply ? (
                <Modal
                    title="Submit this proposal through Claude?"
                    description="Claude's apply task will submit exactly this text and bid on Upwork, once. Check it before confirming."
                    onClose={() => setConfirmApply(false)}
                    busy={busy === 'apply'}
                    role="alertdialog"
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setConfirmApply(false)} disabled={busy === 'apply'}>Cancel</Button>
                            <Button icon={Send} onClick={submit} disabled={busy === 'apply' || Boolean(applyInfo?.blocked_reason)}>{busy === 'apply' ? 'Starting...' : 'Confirm and submit'}</Button>
                        </>
                    )}
                >
                    <dl className="job-facts">
                        <div><dt>Job</dt><dd><a className="strong-link" href={proposal.job.url} target="_blank" rel="noopener noreferrer">{proposal.job.title} <ExternalLink size={13} aria-hidden="true" /></a></dd></div>
                        <div><dt>Bid</dt><dd>{bidLabel(proposal)}</dd></div>
                        <div><dt>Estimated Connects</dt><dd>{proposal.estimated_connects ?? 'Not known until Upwork shows the preview'}</dd></div>
                        <div><dt>Applying as</dt><dd>{`Freelancer ${applyInfo?.freelancer_name || ''}, no boost`}</dd></div>
                    </dl>
                    <Textarea label="Cover letter (as it will be sent)" rows={8} value={proposal.cover_letter || ''} onChange={() => {}} disabled />
                    {(proposal.screening_answers || []).length ? <p className="field-hint">{`${proposal.screening_answers.length} screening answer(s) are sent exactly as shown in the drawer.`}</p> : null}
                    {applyInfo?.blocked_reason ? <div className="notice notice-error" role="alert">{applyInfo.blocked_reason}</div> : null}
                    {errors.status?.[0] || errors.confirmed?.[0] ? <div className="field-error" role="alert">{errors.status?.[0] || errors.confirmed?.[0]}</div> : null}
                </Modal>
            ) : null}

            {askNotSent ? (
                <Modal
                    title="Mark as failed (not sent)?"
                    description="Only do this after checking the job on Upwork: your proposal must not be there. You can then apply again or copy it in yourself."
                    onClose={() => setAskNotSent(false)}
                    busy={busy === 'not-sent'}
                    role="alertdialog"
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setAskNotSent(false)} disabled={busy === 'not-sent'}>Cancel</Button>
                            <Button variant="danger" icon={CircleSlash} onClick={markNotSent} disabled={busy === 'not-sent'}>{busy === 'not-sent' ? 'Saving...' : 'It was not sent'}</Button>
                        </>
                    )}
                />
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
