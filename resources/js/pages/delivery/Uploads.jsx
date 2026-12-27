import React, { useState } from 'react';
import { ExternalLink, FileUp, Link2, Upload } from 'lucide-react';
import { createWordPressDraft, getUploads, movePiece } from '@/api/delivery';
import FormModal from '@/components/forms/FormModal';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';

export default function Uploads({ base }) {
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { feedback, notify, run } = useAction();
    const resource = useResource(() => getUploads(workspaceSlug));
    useLive('delivery', resource.reload);
    const [recording, setRecording] = useState(null);
    async function toWordPress(piece) {
        if (await run(() => createWordPressDraft(workspaceSlug, piece.id), 'Saved as a draft on the site. Check it there, publish it, then record the live address.')) resource.reload();
    }

    const title = { key: 'title', label: 'Piece', render: (piece) => <><a className="client-link" href={`${base}/editor/${piece.id}`}>{piece.title}</a><span className="cell-sub">{piece.client}{piece.type ? ` · ${piece.type}` : ''}</span>{piece.doc_url ? <span className="cell-sub"><a className="link" href={piece.doc_url} target="_blank" rel="noopener noreferrer">Open the document</a></span> : null}</> };

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={workspaceName} title="Upload queue" description="Pieces the client has approved. Upload each one to the client's site, then record its live address." />
            <Resource resource={resource} label="Loading upload queue">
                {(queue) => (
                    <>
                        <Card title="Waiting to go live" padded>
                            {queue.waiting.length ? (
                                <Table rows={queue.waiting} rowKey={(piece) => piece.id} columns={[
                                    title,
                                    { key: 'method', label: 'Where it goes', render: (piece) => <>{piece.method || <span className="table-muted">Not set on the client</span>}{piece.website ? <span className="cell-sub"><a className="link break-all" href={piece.website} target="_blank" rel="noopener noreferrer">{piece.website}</a></span> : null}</> },
                                    { key: 'words', label: 'Words', render: (piece) => formatNumber(piece.words || 0) },
                                    { key: 'approved_at', label: 'Approved', cellClassName: 'cell-nowrap', render: (piece) => formatDate(piece.approved_at) },
                                    { key: 'actions', label: 'Actions', render: (piece) => <RowActions label={`Open actions for ${piece.title}`} actions={[piece.can_wordpress ? { label: 'Put on the site as a draft', icon: FileUp, confirm: { title: 'Send this piece to WordPress?', description: `"${piece.title}" is saved as a draft on the site of ${piece.client}. It is not published.`, confirmLabel: 'Send draft' }, onClick: () => toWordPress(piece) } : null, piece.wordpress_url ? { label: 'Open the draft in WordPress', icon: ExternalLink, onClick: () => window.open(piece.wordpress_url, '_blank', 'noopener') } : null, piece.can_publish ? { label: 'Record live address', icon: Link2, onClick: () => setRecording(piece) } : null, { label: 'Open piece', icon: ExternalLink, href: `${base}/editor/${piece.id}` }]} /> },
                                ]} />
                            ) : <EmptyState icon={Upload} title="Nothing waiting" copy="Pieces appear here once the client has approved them." />}
                        </Card>
                        {queue.tasks.length ? (
                            <Card title="Your other tasks" padded>
                                <Table rows={queue.tasks} rowKey={(task) => task.id} columns={[
                                    { key: 'title', label: 'Task', render: (task) => <><a className="client-link" href={`${base}/tasks?search=${encodeURIComponent(task.title)}`}>{task.title}</a>{task.client ? <span className="cell-sub">{task.client}</span> : null}</> },
                                    { key: 'due', label: 'Due', cellClassName: 'cell-nowrap', render: (task) => formatDate(task.due, 'No due date') },
                                    { key: 'status', label: 'Status', render: (task) => <Badge status={task.status}>{task.status_label}</Badge> },
                                ]} />
                            </Card>
                        ) : null}
                        <Card title="Live in the last 30 days" padded>
                            {queue.live.length ? (
                                <Table rows={queue.live} rowKey={(piece) => piece.id} columns={[
                                    title,
                                    { key: 'url', label: 'Live address', cellClassName: 'cell-break', render: (piece) => <a className="link" href={piece.url} target="_blank" rel="noopener noreferrer">{piece.url}</a> },
                                    { key: 'published_at', label: 'Published', cellClassName: 'cell-nowrap', render: (piece) => formatDate(piece.published_at) },
                                ]} />
                            ) : <p className="muted">Nothing was published in the last 30 days.</p>}
                        </Card>
                    </>
                )}
            </Resource>
            {recording ? (
                <FormModal title="Record live address" description={recording.title} fields={[{ name: 'published_url', label: 'Live address', type: 'url', icon: Link2, placeholder: 'https://', required: true }]} submitLabel="Mark as published" onClose={() => setRecording(null)} onSubmit={async (values) => {
                    await movePiece(workspaceSlug, recording.id, 'publish', values);
                    setRecording(null);
                    notify('Marked as published.');
                    resource.reload();
                }} />
            ) : null}
        </div>
    );
}
