import React, { useState } from 'react';
import { BadgeCheck, Pencil, Save } from 'lucide-react';
import Input from '@/components/forms/Input';
import Textarea from '@/components/forms/Textarea';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import ErrorState from '@/components/ui/ErrorState';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import { useResource } from '@/hooks/useResource';
import { formatNumber } from '@/utils/formatNumber';

const LISTS = { findings: 'What we found', gaps: 'Where they are missing out', quick_wins: 'Quick wins', plan: 'The first 90 days' };

/** The proposal page as the reader will see it. */
function Page({ page }) {
    const { content, figures } = page;
    const facts = [figures?.traffic !== undefined && `${formatNumber(figures.traffic)} visits a month`, figures?.gap !== undefined && `${formatNumber(figures.gap)} missing keywords`, figures?.value && `US$${formatNumber(figures.value)} in ad clicks`].filter(Boolean);

    return (
        <div className="form-stack">
            <strong>{content.headline}</strong>
            {facts.length ? <p className="muted text-sm">{facts.join(' · ')}</p> : null}
            {Object.entries(LISTS).map(([key, label]) => (content[key]?.length ? <div key={key}><strong>{label}</strong><ul className="plain-list">{content[key].map((line) => <li key={line}>{line}</li>)}</ul></div> : null))}
            {content.examples?.length ? <div><strong>Examples of our work</strong><ul className="plain-list">{content.examples.map((example) => <li key={example.id}><a className="link break-all" href={example.url} target="_blank" rel="noopener noreferrer">{example.title}</a></li>)}</ul></div> : null}
            {page.booking_url ? <p className="text-sm break-all">Button to book a call: {page.booking_url}</p> : null}
        </div>
    );
}

/**
 * The email and its proposal page together, before a person approves them.
 *
 * load: () => the review. approve: (hash) => saves the approval of exactly this text. rewrite: (values) => the review
 * of the new text; leave it out when the text is changed elsewhere. Throw or reject to keep the window open.
 */
export default function EmailReview({ load, approve, rewrite = null, approveLabel = 'Approve and schedule', files = [], onClose }) {
    const resource = useResource(load);
    const review = resource.data;
    const [busy, setBusy] = useState(false);
    const [editing, setEditing] = useState(false);
    const [error, setError] = useState(null);

    async function act(action) {
        setBusy(true);
        setError(null);
        try {
            await action();
        } catch (caught) {
            setError(caught.message);
            // Show the text as it is now, so the next approval is about that one.
            if (!editing) resource.reload();
        }
        setBusy(false);
    }

    function save(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        act(async () => {
            const response = await rewrite({ subject: form.get('subject'), body: form.get('body') });
            resource.setData(response.data);
            setEditing(false);
        });
    }

    return (
        <Modal
            title="Review before sending"
            description="Read the email and the page together. Your name and this exact text are kept. If either changes later, it needs a new approval."
            wide
            busy={busy}
            onClose={onClose}
            footer={review && !editing ? (
                <>
                    <Button variant="secondary" onClick={onClose} disabled={busy}>Not now</Button>
                    {rewrite && review.can_approve ? <Button icon={Pencil} variant="secondary" onClick={() => setEditing(true)} disabled={busy}>Edit email</Button> : null}
                    {review.can_approve ? <Button icon={BadgeCheck} loading={busy} disabled={Boolean(review.problem)} onClick={() => act(() => approve(review.hash))}>{approveLabel}</Button> : null}
                </>
            ) : null}
        >
            {error ? <ErrorState title={editing ? 'Not saved' : 'Not approved'} copy={error} /> : null}
            <Resource resource={resource} label="Loading the email">
                {() => (
                    <div className="form-stack">
                        {review.note ? <p className="notice notice-info">{review.note}</p> : null}
                        {review.problem ? <p className="notice notice-warning">{review.problem}</p> : null}
                        <p className="text-sm">To <strong>{review.company}</strong>, <span className="break-all">{review.to}</span>{review.source ? `. Source of the address: ${review.source}` : ''}.</p>
                        {editing ? (
                            <form className="form-stack" onSubmit={save}>
                                <Input icon={Pencil} name="subject" label="Subject" defaultValue={review.subject} maxLength={200} required />
                                <Textarea name="body" label="Email" rows={10} defaultValue={review.body} required />
                                <div className="inline-actions action-group-end">
                                    <Button variant="secondary" onClick={() => setEditing(false)} disabled={busy}>Cancel</Button>
                                    <Button type="submit" icon={Save} loading={busy}>Save and review again</Button>
                                </div>
                            </form>
                        ) : (
                            <div className="grid-two divided">
                                <section aria-label="Email" className="form-stack">
                                    <h3 className="card-title">Email</h3>
                                    <strong>{review.subject}</strong>
                                    <p className="preserve-lines break-words">{review.body}</p>
                                    {files.length ? <p className="text-sm">Files: {files.join(', ')}</p> : null}
                                    <p className="muted text-sm">Our postal address and an unsubscribe link are added.</p>
                                </section>
                                <section aria-label="Proposal page" className="form-stack">
                                    <h3 className="card-title">Proposal page {review.page ? <Badge status={review.page.is_public ? 'live' : 'draft'}>{review.page.is_public ? 'Visible by link' : 'Private'}</Badge> : null}</h3>
                                    {review.page && !review.page.is_public ? <p className="muted text-sm">Your approval makes this page visible to anyone with the link.</p> : null}
                                    {review.page ? <Page page={review.page} /> : <p className="muted">This email does not link to a page.</p>}
                                </section>
                            </div>
                        )}
                    </div>
                )}
            </Resource>
        </Modal>
    );
}
