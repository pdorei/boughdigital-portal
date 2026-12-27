import React from 'react';
import { assignWriter, matchWriters } from '@/api/delivery';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

/** Why a writer fits, in one line. */
export function writerFacts(writer) {
    return [
        writer.account_writer && 'Account writer', writer.industry_rating && `Topic ${writer.industry_rating}/10`, writer.type_rating && `Type ${writer.type_rating}/10`,
        writer.score && `Average score ${writer.score}`, writer.free_hours !== null && `${writer.free_hours} of ${writer.hours} hours free this week`,
    ].filter(Boolean).join(' · ') || 'No ratings, scores or hours yet';
}

/** Writers who may work for this client, the best match first. */
export default function AssignWriterModal({ pieceId, title, currentId = null, onAssigned, onClose }) {
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, run } = useAction();
    const resource = useResource(() => matchWriters(workspaceSlug, pieceId), [pieceId]);

    async function assign(writer) {
        const response = await run(() => assignWriter(workspaceSlug, pieceId, writer.id));
        if (response) onAssigned(writer, response.data);
    }

    return (
        <Modal title="Assign a writer" description={title} wide busy={busy} onClose={onClose}>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Looking for the best match">
                {(writers) => (writers.length ? (
                    <ul className="list">
                        {writers.slice(0, 10).map((writer) => (
                            <li className="list-row list-row-center" key={writer.id}>
                                <span><strong>{writer.name}</strong><span className="cell-sub">{writerFacts(writer)}</span></span>
                                <Button variant="secondary" disabled={busy || writer.id === currentId} onClick={() => assign(writer)}>{writer.id === currentId ? 'Assigned' : 'Assign'}</Button>
                            </li>
                        ))}
                    </ul>
                ) : <p className="muted">No writer has access to this client. Give one access in Team first.</p>)}
            </Resource>
        </Modal>
    );
}
