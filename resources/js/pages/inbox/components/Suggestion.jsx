import React, { useState } from 'react';
import { Check, MessageCircleQuestion, RotateCcw, X } from 'lucide-react';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import { useDateFormatter } from '@/hooks/useDateFormatter';

const ACTIONS = { approve: 'Record approval', changes: 'Request revisions', clarify: 'Ask the client', dismiss: 'Dismiss' };
const DONE = { approve: 'Approval recorded', changes: 'Revisions requested', clarify: 'Question written', dismiss: 'Dismissed' };
const QUESTION = 'Hi,\n\nThank you for your message. Could you tell us which piece you mean and exactly what you would like us to change?\n\nThank you';

/** What the message suggests for a piece of work. Nothing happens to the piece until a person confirms here. */
export default function Suggestion({ message, base, busy, onDecide }) {
    const { formatDateTime } = useDateFormatter();
    const [choosing, setChoosing] = useState(null);
    const { suggestion } = message;
    const open = suggestion.status === 'open';
    const possible = (action) => suggestion.pieces.filter((piece) => piece[action]);
    const buttons = !suggestion.can || suggestion.status === 'dismissed' ? [] : [
        possible('approve').length && { action: 'approve', icon: Check },
        possible('changes').length && { action: 'changes', icon: RotateCcw },
        message.can.reply && { action: 'clarify', icon: MessageCircleQuestion },
        open && { action: 'dismiss', icon: X },
    ].filter(Boolean);
    const suggested = possible(choosing).find((piece) => piece.id === suggestion.article_id);

    return (
        <section className="form-stack" aria-label="Suggested step">
            {suggestion.status ? (
                <div className="notice notice-info">
                    <strong>{open ? `Suggested: ${suggestion.action ? ACTIONS[suggestion.action].toLowerCase() : 'decide for each piece'}` : 'This message has been dealt with'}</strong>
                    <p>{suggestion.reason}</p>
                    {open ? <p className="text-sm">Nothing changes until you decide.</p> : null}
                </div>
            ) : null}
            {buttons.length ? (
                <div className="inline-actions">
                    {buttons.map(({ action, icon }) => <Button key={action} icon={icon} variant={open && action === suggestion.action ? 'primary' : 'secondary'} disabled={busy} onClick={() => setChoosing(action)}>{ACTIONS[action]}</Button>)}
                </div>
            ) : null}
            {suggestion.decisions.length ? (
                <ul className="list">
                    {suggestion.decisions.map((decision) => (
                        <li className="list-row" key={decision.id}>
                            <div>
                                <strong>{DONE[decision.action]}</strong> {decision.outcome === 'modified' ? <Badge>Differs from the suggestion</Badge> : null}
                                {decision.piece ? <span className="cell-sub"><a className="link" href={`${base}/editor/${decision.piece.id}`}>{decision.piece.title}</a>: {decision.from} → {decision.to}</span> : null}
                                <span className="cell-sub">{decision.by || 'Deleted account'}, {formatDateTime(decision.at)}</span>
                            </div>
                        </li>
                    ))}
                </ul>
            ) : null}
            {choosing ? (
                <FormModal
                    key={choosing}
                    title={ACTIONS[choosing]}
                    description={{
                        approve: 'The piece becomes approved and goes to the upload queue.',
                        changes: 'The piece goes back to the writer. A piece that is already approved is reopened.',
                        clarify: "Your question goes to the outbox. The client's Team Leader approves it before it is sent.",
                        dismiss: 'No piece is changed. The message stays in the inbox.',
                    }[choosing]}
                    fields={[
                        (choosing === 'approve' || choosing === 'changes') && {
                            name: 'article_id', label: 'Piece', type: 'select', value: suggested?.id ?? '',
                            options: [{ value: '', label: 'Choose the piece' }, ...possible(choosing).map((piece) => ({ value: piece.id, label: `${piece.title} (${piece.stage_label})` }))],
                        },
                        choosing === 'clarify'
                            ? { name: 'note', label: 'Your question', type: 'textarea', rows: 8, value: QUESTION }
                            : { name: 'note', label: choosing === 'changes' ? 'What should change' : 'Note (optional)', type: 'textarea', rows: choosing === 'changes' ? 6 : 3, value: choosing === 'changes' ? message.body : '' },
                    ]}
                    submitLabel={ACTIONS[choosing]}
                    onClose={() => setChoosing(null)}
                    onSubmit={async (values) => {
                        const piece = suggestion.pieces.find((item) => item.id === Number(values.article_id));
                        await onDecide({ action: choosing, note: values.note, ...(piece ? { article_id: piece.id, stage: piece.stage } : {}) }, `${DONE[choosing]}.`);
                        setChoosing(null);
                    }}
                />
            ) : null}
        </section>
    );
}
