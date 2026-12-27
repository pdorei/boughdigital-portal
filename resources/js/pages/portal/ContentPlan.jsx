import React, { useState } from 'react';
import { Check, FileText, MessageSquare } from 'lucide-react';
import { decideOnPiece, getContentPiece, getContentPlan } from '@/api/clientPortal';
import PieceResults, { ResultsLine } from '@/components/delivery/PieceResults';
import Textarea from '@/components/forms/Textarea';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import RichText from '@/components/ui/RichText';
import Card from '@/components/ui/Card';
import Drawer from '@/components/ui/Drawer';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { usePortalClient } from '@/hooks/usePortalClient';
import { useResource } from '@/hooks/useResource';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';

const TONES = { 'Ready for your review': 'check', Approved: 'done', Published: 'done', Planned: 'default' };

function PieceDrawer({ id, results, clientId, onClose, onDecided }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, run } = useAction();
    const resource = useResource(() => getContentPiece(workspaceSlug, clientId, id), [id]);
    const [note, setNote] = useState('');
    const piece = resource.data;

    async function decide(approve) {
        const response = await run(() => decideOnPiece(workspaceSlug, clientId, id, { approve, note: note.trim() || null }), approve ? 'Thank you. The piece is approved.' : 'Thank you. We will make the changes.');
        if (response) {
            setNote('');
            resource.setData(response.data);
            onDecided();
        }
    }

    return (
        <Drawer title={piece?.title || 'Piece'} subtitle={piece ? piece.type : null} busy={busy} onClose={onClose}>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading piece">
                {(data) => (
                    <div className="form-stack">
                        <div><Badge status={TONES[data.status] || 'in_progress'}>{data.status}</Badge></div>
                        {data.url ? <a className="link break-all" href={data.url} target="_blank" rel="noopener noreferrer">{data.url}</a> : null}
                        {data.url && results ? <PieceResults results={results} /> : null}
                        {data.body ? <RichText text={data.body} /> : <p className="muted">The text appears here when it is ready for you.</p>}
                        {data.comments.length ? <div><h3 className="card-title">Your comments</h3><ul className="message-list">{data.comments.map((comment) => <li key={comment.at}><p className="preserve-lines">{comment.body}</p><small>{formatDateTime(comment.at)}</small></li>)}</ul></div> : null}
                        {data.can.decide && can('portal.content.approve') ? (
                            <>
                                <Textarea label="Your comments" rows={4} value={note} onChange={(event) => setNote(event.target.value)} hint="Needed when you ask for changes." />
                                <div className="inline-actions">
                                    <Button icon={Check} variant="accent" loading={busy} onClick={() => decide(true)}>Approve</Button>
                                    <Button icon={MessageSquare} variant="secondary" disabled={busy || !note.trim()} onClick={() => decide(false)}>Ask for changes</Button>
                                </div>
                            </>
                        ) : null}
                    </div>
                )}
            </Resource>
        </Drawer>
    );
}

export default function ContentPlan() {
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { clientId, clientName } = usePortalClient();
    const resource = useResource(() => getContentPlan(workspaceSlug, clientId));
    useLive(clientId ? `client:${clientId}` : null, resource.reload);
    const [openId, setOpenId] = useState(() => Number(new URLSearchParams(window.location.search).get('piece')) || null);
    const [type, setType] = useState('');
    const types = [...new Set((resource.data || []).map((piece) => piece.type).filter(Boolean))];
    const showWriter = resource.data?.some((piece) => 'writer' in piece);

    return (
        <div className="page-stack">
            <PageHeader eyebrow={clientName || workspaceName} title="Content plan" description="Every piece we are planning, writing and publishing for you." />
            <Card padded>
                <Resource resource={resource} label="Loading content plan">
                    {(pieces) => (pieces.length ? (
                        <>
                        {types.length > 1 ? (
                            <div className="tabs" role="tablist" aria-label="Content types">
                                {['', ...types].map((item) => <button key={item} className={`tab${type === item ? ' is-active' : ''}`} type="button" role="tab" aria-selected={type === item} onClick={() => setType(item)}>{item || 'All'} <span className="count-pill">{pieces.filter((piece) => !item || piece.type === item).length}</span></button>)}
                            </div>
                        ) : null}
                        <Table wide rows={pieces.filter((piece) => !type || piece.type === type)} rowKey={(piece) => piece.id} columns={[
                            { key: 'title', label: 'Piece', render: (piece) => <>{piece.planned ? <strong>{piece.title}</strong> : <button className="client-link link-button" type="button" onClick={() => setOpenId(piece.id)}>{piece.title}</button>}<span className="cell-sub">{[piece.type, piece.keyword].filter(Boolean).join(' · ')}</span></> },
                            { key: 'status', label: 'Status', render: (piece) => <Badge status={TONES[piece.status] || 'in_progress'}>{piece.status}</Badge> },
                            { key: 'due', label: 'Due', cellClassName: 'cell-nowrap', render: (piece) => formatDate(piece.due, 'Not set') },
                            { key: 'words', label: 'Words', render: (piece) => (piece.words ? formatNumber(piece.words) : '—') },
                            { key: 'volume', label: 'Searches a month', render: (piece) => (piece.volume ? formatNumber(piece.volume) : '—') },
                            { key: 'results', label: 'Results', render: (piece) => (piece.url ? <ResultsLine results={piece.results} /> : '—') },
                            ...(showWriter ? [{ key: 'writer', label: 'Writer', render: (piece) => piece.writer || '—' }] : []),
                        ]} />
                        </>
                    ) : <EmptyState icon={FileText} title="Nothing planned yet" copy="Your content plan appears here once we start." />)}
                </Resource>
            </Card>
            {openId ? <PieceDrawer id={openId} results={resource.data?.find((piece) => piece.id === openId)?.results} clientId={clientId} onClose={() => setOpenId(null)} onDecided={resource.reload} /> : null}
        </div>
    );
}
