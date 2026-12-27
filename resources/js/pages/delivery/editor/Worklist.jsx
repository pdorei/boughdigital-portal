import React from 'react';
import { getWorklist } from '@/api/delivery';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

function Pieces({ pieces, base, currentId, empty }) {
    const { formatDate } = useDateFormatter();
    if (!pieces.length) return <p className="muted">{empty}</p>;

    return (
        <ul className="list">
            {pieces.map((piece) => (
                <li className="list-row list-row-center" key={piece.id}>
                    <span>{piece.id === currentId ? <strong>{piece.title}, open now</strong> : <a className="client-link" href={`${base}/editor/${piece.id}`}>{piece.title}</a>}<span className="cell-sub">{[piece.client.name, piece.due ? `Due ${formatDate(piece.due)}` : null].filter(Boolean).join(' · ')}</span></span>
                    <Badge status={piece.stage}>{piece.stage_label}</Badge>
                </li>
            ))}
        </ul>
    );
}

/** What is due next and what was finished last, to go from one piece to another. */
export default function Worklist({ base, currentId }) {
    const { workspaceSlug } = useWorkspace();
    const resource = useResource(() => getWorklist(workspaceSlug));

    return (
        <Resource resource={resource} label="Loading other pieces">
            {(lists) => (
                <div className="grid-two">
                    <Card title="Due next" padded><Pieces pieces={lists.next} base={base} currentId={currentId} empty="Nothing else is open." /></Card>
                    <Card title="Finished last" padded><Pieces pieces={lists.finished} base={base} currentId={currentId} empty="Nothing is finished yet." /></Card>
                </div>
            )}
        </Resource>
    );
}
