import React, { useState } from 'react';
import { Link2 } from 'lucide-react';
import { deliverPiece, movePiece, startPiece } from '@/api/delivery';
import FormModal from '@/components/forms/FormModal';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';

/** What each step is called, and what it asks for. The server decides which are offered. */
const ACTIONS = {
    start: { label: 'Start delivery', done: 'Delivery started.' },
    brief_ready: { label: 'Mark brief as ready', done: 'The brief is ready.' },
    start_writing: { label: 'Start writing', done: 'Writing started.' },
    submit: { label: 'Submit for checking', done: (response) => (response.data.stage === 'tl_edit' ? 'Submitted to the Team Leader.' : 'Submitted. The check runs next.') },
    send_to_client: { label: 'Send to client', done: 'The client can now review it. The email waits in the outbox.' },
    release: { label: 'Release without client review', done: 'Released. This type has no client review.' },
    request_revisions: { label: 'Ask for revisions', done: 'Sent back to the writer.', note: 'What needs to change?', secondary: true },
    client_approve: { label: 'Record client approval', done: 'Client approval recorded.', note: 'How and when did the client approve it?' },
    client_changes: { label: 'Record client changes', done: 'Sent back for revisions.', note: 'What did the client ask for?', secondary: true },
    deliver: { label: 'Deliver', done: (response) => response.message, delivery: true },
    publish: { label: 'Record live address', done: 'Marked as published.', url: true },
    reopen: { label: 'Reopen', done: 'Reopened for revisions.', note: 'Why is it being reopened? The client has to approve it again.', secondary: true },
};

export default function StageBar({ piece, busy, act, workspaceSlug }) {
    const [asking, setAsking] = useState(null);
    const current = piece.steps.findIndex((step) => step.value === piece.stage);
    const send = (action, values) => (action === 'start' ? startPiece(workspaceSlug, piece.id) : action === 'deliver' ? deliverPiece(workspaceSlug, piece.id, values.method) : movePiece(workspaceSlug, piece.id, action, values));

    return (
        <Card padded>
            <div className="form-stack">
                <ol className="stage-steps" aria-label="Delivery stages">
                    {piece.steps.map((step, index) => (
                        <li key={step.value} className={index === current ? 'is-current' : index < current ? 'is-past' : undefined} aria-current={index === current ? 'step' : undefined}>{step.label}</li>
                    ))}
                </ol>
                {piece.actions.length ? (
                    <div className="inline-actions">
                        {piece.actions.filter((action) => ACTIONS[action]).map((action) => {
                            const { label, done, note, url, secondary, delivery } = ACTIONS[action];

                            return <Button key={action} variant={secondary ? 'secondary' : 'accent'} disabled={busy} onClick={() => (note || url || delivery ? setAsking(action) : act(() => send(action), done))}>{label}</Button>;
                        })}
                    </div>
                ) : null}
                {piece.actions.includes('submit') && piece.ai_available ? <p className="muted text-sm">Run the self-check under Prompts before you submit.</p> : null}
                {piece.review.can_tick && piece.review.ticked.length < piece.review.points.length ? <p className="notice notice-info">Tick the review checklist under Scores before this piece goes out. {piece.review.ticked.length} of {piece.review.points.length} points are ticked for this version.</p> : null}
                {piece.leader_note ? <p className="notice">{piece.leader_note}</p> : null}
                {piece.published_url ? <p className="text-sm">Live at <a className="link break-all" href={piece.published_url} target="_blank" rel="noopener noreferrer">{piece.published_url}</a></p> : null}
            </div>
            {asking ? (
                <FormModal
                    title={ACTIONS[asking].label}
                    description={ACTIONS[asking].delivery ? 'An email about it waits for the Team Leader in the outbox. The piece becomes Delivered when that email has really been sent.' : null}
                    fields={[ACTIONS[asking].delivery ? { name: 'method', label: 'How does the client get it?', type: 'select', value: piece.delivery_method || piece.usual_delivery || piece.delivery_methods[0], options: piece.delivery_methods.map((method) => ({ value: method, label: method })) } : ACTIONS[asking].url ? { name: 'published_url', label: 'Live address', type: 'url', icon: Link2, placeholder: 'https://', required: true } : { name: 'note', label: ACTIONS[asking].note, type: 'textarea', rows: 5 }]}
                    submitLabel={ACTIONS[asking].label}
                    onClose={() => setAsking(null)}
                    onSubmit={async (values) => {
                        let failure = null;
                        const response = await act(() => send(asking, values).catch((error) => { failure = error; throw error; }), ACTIONS[asking].done);
                        if (failure) throw failure;
                        if (response) setAsking(null);
                        else throw Object.assign(new Error('The text could not be saved, so nothing was changed.'), { errors: {} });
                    }}
                />
            ) : null}
        </Card>
    );
}
