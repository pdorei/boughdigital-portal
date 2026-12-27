import React, { useState } from 'react';
import { MessageSquarePlus } from 'lucide-react';
import { commentOnPiece, resolveComment } from '@/api/delivery';
import Textarea from '@/components/forms/Textarea';
import Button from '@/components/ui/Button';
import { useDateFormatter } from '@/hooks/useDateFormatter';

/** Comments can point at selected text; the quoted words are kept with them. */
export default function CommentsPanel({ piece, busy, act, workspaceSlug, selection, find }) {
    const { formatDateTime } = useDateFormatter();
    const [body, setBody] = useState('');
    const [showResolved, setShowResolved] = useState(false);
    const resolved = piece.comments.filter((comment) => comment.resolved).length;
    const anchor = selection.slice(0, 500);

    async function submit(event) {
        event.preventDefault();
        if (await act(() => commentOnPiece(workspaceSlug, piece.id, { body, anchor: anchor || null }), 'Comment added.')) setBody('');
    }

    return (
        <div className="form-stack">
            <ul className="message-list">
                {piece.comments.filter((comment) => showResolved || !comment.resolved).map((comment) => (
                    <li key={comment.id} className={comment.from_client ? 'is-client' : undefined}>
                        {comment.anchor ? <button className="comment-anchor" type="button" onClick={() => find(comment.anchor)}>“{comment.anchor}”</button> : null}
                        <p className="preserve-lines">{comment.body}</p>
                        <small>{comment.by || 'Former member'} · {formatDateTime(comment.at)}{comment.resolved ? ' · Resolved' : ''}</small>
                        {!comment.resolved && piece.can.comment ? <button className="link link-button text-sm" type="button" disabled={busy} onClick={() => act(() => resolveComment(workspaceSlug, piece.id, comment.id), 'Comment resolved.')}>Resolve</button> : null}
                    </li>
                ))}
            </ul>
            {!piece.comments.length ? <p className="muted">No comments yet.</p> : null}
            {resolved ? <button className="link link-button text-sm" type="button" onClick={() => setShowResolved(!showResolved)}>{showResolved ? 'Hide resolved' : `Show ${resolved} resolved`}</button> : null}
            {piece.can.comment ? (
                <form className="form-stack" onSubmit={submit}>
                    {anchor ? <p className="muted text-sm">About: “{anchor.length > 120 ? `${anchor.slice(0, 120)}…` : anchor}”</p> : <p className="muted text-sm">Select words in the text to comment on them.</p>}
                    <Textarea label="Comment" rows={3} value={body} onChange={(event) => setBody(event.target.value)} />
                    <div><Button type="submit" icon={MessageSquarePlus} loading={busy} disabled={!body.trim()}>Add comment</Button></div>
                </form>
            ) : null}
        </div>
    );
}
