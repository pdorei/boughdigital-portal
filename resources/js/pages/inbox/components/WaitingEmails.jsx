import React, { useEffect, useState } from 'react';
import { Eye, Pause, Pencil } from 'lucide-react';
import { getOutbox } from '@/api/inbox';
import Card from '@/components/ui/Card';
import RowActions from '@/components/ui/RowActions';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useLive } from '@/hooks/useLive';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import EmailDialog from '@/pages/inbox/components/EmailDialog';

/**
 * The emails that wait for this person: their own clients for a Team Leader, all of them for an Admin.
 * Shows nothing when there are none. `stamp` reloads it, `hidden` keeps only the count, `onSeeAll` opens the outbox on the same page.
 */
export default function WaitingEmails({ base, onCount = null, stamp = null, hidden = false, onSaved = null, onSeeAll = null }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const [modal, setModal] = useState(null);
    const resource = useResource(() => getOutbox(workspaceSlug, { to_approve: 1, per_page: 5 }), [stamp]);
    useLive('outbox', resource.reload);
    const rows = resource.data || [];
    const total = resource.response?.meta?.total ?? 0;

    useEffect(() => { onCount?.(total); }, [onCount, total]);

    if (hidden) return null;

    const seeAll = onSeeAll
        ? <button type="button" className="link link-button" onClick={onSeeAll}>See all</button>
        : <a className="link" href={`${base}/inbox?tab=outbox`}>See all</a>;

    return (
        <>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {resource.error ? <p className="notice notice-warning">Emails that wait for approval could not be loaded. {resource.error}</p> : null}
            {rows.length ? (
                <Card title={`Waiting for approval (${total})`} action={total > rows.length ? seeAll : null} padded>
                    <ul className="list">
                        {rows.map((email) => (
                            <li className="list-row list-row-center" key={email.id}>
                                <span>
                                    <button type="button" className="client-link link-button" onClick={() => setModal({ type: 'view', email })}>{email.subject}</button>
                                    <span className="cell-sub">{email.client.name}, to {email.to}. Written {formatDateTime(email.created_at)}{email.attachments.length ? `. ${email.attachments.length} ${email.attachments.length === 1 ? 'file' : 'files'}` : ''}</span>
                                </span>
                                <RowActions label={`Open actions for ${email.subject}`} actions={[
                                    { label: email.can.approve || email.can.approve_first ? 'Read and approve' : 'View', icon: Eye, onClick: () => setModal({ type: 'view', email }) },
                                    email.can.edit ? { label: 'Edit', icon: Pencil, onClick: () => setModal({ type: 'edit', email }) } : null,
                                    email.can.hold ? { label: 'Hold', icon: Pause, onClick: () => setModal({ type: 'hold', email }) } : null,
                                ]} />
                            </li>
                        ))}
                    </ul>
                </Card>
            ) : null}
            {modal ? <EmailDialog modal={modal} setModal={setModal} busy={busy} run={run} notify={notify} onSaved={(email) => { resource.reload(); onSaved?.(email); }} /> : null}
        </>
    );
}
