import React, { useState } from 'react';
import { Check, Copy, Pencil, Plus } from 'lucide-react';
import { addWriterStep, changeWriterStep, draftWriterStep, getWriterReview, markWriterStepSent } from '@/api/people';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

const messageFields = (draft) => [
    { name: 'subject', label: 'Subject', value: draft.subject, maxLength: 200, required: true },
    { name: 'message', label: 'Message', type: 'textarea', rows: 14, value: draft.message, hint: 'Fill in everything between < and >.', required: true },
    { name: 'note', label: 'Internal note (optional). The writer never sees it', type: 'textarea', rows: 2, value: draft.note },
];

/** The next step with a writer. The portal prepares, a person decides and sends. For Team Leaders and Admins only. */
export default function WriterReview({ writerId }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const resource = useResource(() => getWriterReview(workspaceSlug, writerId), [writerId]);
    const [form, setForm] = useState(null);

    const done = (response, message) => { resource.setData(response.data); setForm(null); notify(message); };
    const copy = (step) => navigator.clipboard.writeText(`${step.subject}\n\n${step.message}`).then(() => notify('Copied. Send it to the writer yourself.'), () => notify('Copying was blocked. Select the text and copy it.', 'error'));

    async function choose(values) {
        const response = await draftWriterStep(workspaceSlug, writerId, { kind: values.kind, article_id: values.article_id });
        setForm({ type: 'write', kind: values.kind, article_id: values.article_id, ...response.data });
    }

    return (
        <section className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading the next step">
                {(review) => (
                    <>
                        <h3 className="card-title">Next step</h3>
                        <p>{review.advice}</p>
                        <p className="muted text-sm">{[review.tier, review.score !== null && `Average ${review.score} in 90 days`, review.previous_score !== null && `${review.previous_score} in the 90 days before`, review.last_work && `Last work ${formatDate(review.last_work)}`].filter(Boolean).join(' · ') || 'No scores yet'}</p>
                        <div className="inline-actions">
                            <Button icon={Plus} variant="secondary" onClick={() => setForm({ type: 'choose', kind: review.step })}>Prepare a message</Button>
                            <Button icon={Pencil} variant="secondary" onClick={() => setForm({ type: 'note' })}>Add internal note</Button>
                        </div>
                        {review.steps.length ? (
                            <ol className="list">
                                {review.steps.map((step) => (
                                    <li className="list-row" key={step.id}>
                                        <span>
                                            <strong>{step.label}</strong> {step.kind === 'note' ? null : <Badge status={step.sent_at ? 'done' : 'pending'}>{step.sent_at ? 'Sent' : 'Not sent'}</Badge>}
                                            <span className="cell-sub">{[formatDate(step.at), step.by, step.piece, step.sent_at && `Sent ${formatDate(step.sent_at)}`].filter(Boolean).join(' · ')}</span>
                                            {step.note ? <span className="preserve-lines">Internal: {step.note}</span> : null}
                                            {step.message ? <details><summary>{step.subject}</summary><span className="preserve-lines">{step.message}</span></details> : null}
                                            {step.can_send ? (
                                                <span className="inline-actions">
                                                    <Button icon={Pencil} variant="secondary" onClick={() => setForm({ type: 'change', ...step })}>Edit</Button>
                                                    <Button icon={Copy} variant="secondary" onClick={() => copy(step)} disabled={Boolean(step.open)}>Copy</Button>
                                                    <Button icon={Check} loading={busy} disabled={Boolean(step.open)} onClick={async () => { const response = await run(() => markWriterStepSent(workspaceSlug, writerId, step.id), 'Marked as sent.'); if (response) resource.setData(response.data); }}>I sent this</Button>
                                                </span>
                                            ) : null}
                                            {step.open ? <span className="cell-sub">Fill in {step.open} first.</span> : null}
                                        </span>
                                    </li>
                                ))}
                            </ol>
                        ) : null}
                        <p className="muted text-sm">The writer does not see this section. The portal never sends these messages.</p>
                        {form?.type === 'choose' ? (
                            <FormModal title="Prepare a message" description="The text comes from the writer framework. You can change every word." submitLabel="Show the text" fields={[
                                { name: 'kind', label: 'Message', type: 'select', value: review.kinds.some((kind) => kind.value === form.kind) ? form.kind : review.kinds[0].value, options: review.kinds },
                                { name: 'article_id', label: 'About', type: 'select', value: '', options: [{ value: '', label: 'No single piece' }, ...review.pieces] },
                            ]} onClose={() => setForm(null)} onSubmit={choose} />
                        ) : null}
                        {form?.type === 'write' ? <FormModal key="write" title="Check the message" wide fields={messageFields(form)} submitLabel="Keep message" onClose={() => setForm(null)} onSubmit={async (values) => done(await addWriterStep(workspaceSlug, writerId, { kind: form.kind, article_id: form.article_id, ...values }), 'Message kept. Copy it and send it yourself.')} /> : null}
                        {form?.type === 'change' ? <FormModal key="change" title="Edit message" wide fields={messageFields(form)} onClose={() => setForm(null)} onSubmit={async (values) => done(await changeWriterStep(workspaceSlug, writerId, form.id, values), 'Message saved.')} /> : null}
                        {form?.type === 'note' ? <FormModal title="Add internal note" fields={[{ name: 'note', label: 'Note', type: 'textarea', required: true, maxLength: 5000 }]} onClose={() => setForm(null)} onSubmit={async (values) => done(await addWriterStep(workspaceSlug, writerId, { kind: 'note', ...values }), 'Note saved.')} /> : null}
                    </>
                )}
            </Resource>
        </section>
    );
}
