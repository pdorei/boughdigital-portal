import React, { useState } from 'react';
import { Archive, RefreshCw, Send } from 'lucide-react';
import { chosenFiles } from '@/api/client';
import { actOnMessage, fetchMessageFile, getMessage } from '@/api/inbox';
import Checkbox from '@/components/forms/Checkbox';
import FilesInput from '@/components/forms/FilesInput';
import Select from '@/components/forms/Select';
import Textarea from '@/components/forms/Textarea';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Drawer from '@/components/ui/Drawer';
import FileLinks from '@/components/ui/FileLinks';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { waitingTime } from '@/utils/date';
import Suggestion from '@/pages/inbox/components/Suggestion';

/** What became of our answer in test mode. */
export const ANSWER = { simulated: 'Answer simulated, not sent', portal: 'Answered in the portal. Email simulated, not sent' };

export default function MessageDrawer({ id, base, clients, onClose, onChanged }) {
    const { options, workspaceSlug } = useWorkspace();
    const { formatDate, formatDateTime } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const resource = useResource(() => getMessage(workspaceSlug, id), [id]);
    const [documents, setDocuments] = useState([]);

    async function act(action, data, done) {
        const response = await run(() => actOnMessage(workspaceSlug, id, action, data), done);
        if (!response) return;
        onChanged();
        // Handed to someone else, so this person can no longer open it.
        if (response.data) resource.setData(response.data);
        else onClose();
    }

    async function reread() {
        const response = await run(() => fetchMessageFile(workspaceSlug, id));
        if (response) resource.setData(response.data);
    }

    /** Errors go back to the form, so it stays open with what was typed. */
    async function decide(data, done) {
        const response = await actOnMessage(workspaceSlug, id, 'decide', data);
        notify(done);
        onChanged();
        if (response.data) resource.setData(response.data);
        else onClose();
    }

    return (
        <Drawer title={resource.data?.from || 'Message'} subtitle={resource.data ? `${resource.data.channel} · ${formatDateTime(resource.data.received_at)}` : null} busy={busy} onClose={onClose}>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading message">
                {(message) => (
                    <div className="form-stack">
                        <div className="inline-actions">
                            <Badge status={message.status}>{message.status}</Badge>
                            {['open', 'pending'].includes(message.status) ? <span className="muted text-sm">Waiting {waitingTime(message.received_at)}</span> : null}
                            {message.client ? <a className="link" href={`${base}/clients/${message.client.slug}`}>{message.client.name}</a> : null}
                            {message.article ? <a className="link" href={`${base}/editor/${message.article.id}`}>{message.article.title}</a> : null}
                        </div>
                        {message.answer ? <p className="notice notice-warning">{message.answer === 'portal' ? 'The client can read our answer in their portal. The email about it was simulated, not sent.' : 'Our answer was simulated, not sent. The client did not receive it, so this message is still waiting.'}</p> : null}
                        {message.from_address ? <p className="muted text-sm break-all">{message.from_address}</p> : null}
                        <p className="notice preserve-lines">{message.body}</p>
                        <FileLinks files={message.files} preview />
                        {message.media?.status === 'waiting' ? <p className="muted text-sm">The file is being read from WhatsApp. Open this message again in a moment.</p> : null}
                        {message.media?.status === 'failed' ? <div className="notice notice-warning"><p>{message.media.error}</p>{message.can.reply ? <Button icon={RefreshCw} variant="secondary" loading={busy} onClick={reread}>Try again</Button> : null}</div> : null}
                        {message.needs_review ? <p className="notice notice-warning">Nobody has confirmed what this is about. Choose the category to send it to the right person.</p> : null}
                        {message.routing_note ? <p className="muted text-sm">{message.routing_note}</p> : null}
                        {message.task ? <p className={`notice${message.task.needs_date ? ' notice-warning' : ''}`}>Task from this message: <a className="link" href={`${base}/tasks?task=${message.task.id}`}>{message.task.title}</a>. {message.task.needs_date ? `It has no due date yet.${message.task.owner ? ` ${message.task.owner} still has to set one.` : ''}` : message.task.due_date ? `Due ${formatDate(message.task.due_date)}.` : ''}</p> : null}
                        {message.suggestion ? <Suggestion message={message} base={base} busy={busy} onDecide={decide} /> : null}
                        <div className="form-row">
                            {message.can.reassign ? <Select key={`c-${message.category}`} label={message.triage_source === 'ai' && !message.needs_review ? `Category (AI, ${message.confidence}% sure)` : 'Category'} value={message.category || ''} disabled={busy} onChange={(event) => act('confirm', { category: event.target.value }, 'Category saved.')} options={[...(message.category ? [] : [{ value: '', label: 'Choose a category', disabled: true }]), ...options.inbox_categories]} /> : null}
                            {message.can.reassign && message.assignees.length ? <Select label="Owner" value={message.assignee?.id || ''} disabled={busy} onChange={(event) => act('reassign', { assigned_to: Number(event.target.value) }, 'Message reassigned.')} options={[...(message.assignee ? [] : [{ value: '', label: 'Nobody', disabled: true }]), ...message.assignees]} /> : null}
                        </div>
                        {message.needs_review && message.category && message.can.reassign ? <div><Button variant="secondary" loading={busy} onClick={() => act('confirm', { category: message.category }, 'Category confirmed.')}>Confirm "{message.category_label}"</Button></div> : null}
                        {!message.client && !message.lead && message.can.reassign && clients.length ? <Select label="Link to a client" value="" disabled={busy} onChange={(event) => act('link', { client_id: Number(event.target.value) }, 'Client linked.')} options={[{ value: '', label: 'Choose a client' }, ...clients]} /> : null}
                        {message.can.reply ? (
                            <form className="form-stack" onSubmit={(event) => { event.preventDefault(); const form = new FormData(event.currentTarget); act('reply', { body: form.get('body'), document_ids: documents, files: chosenFiles(form) }, message.client ? 'Reply sent to the outbox for approval.' : ({ data }) => (data?.status === 'open' ? 'Recorded as simulated. Nothing was sent.' : 'Reply sent.')); }}>
                                {message.live ? null : <p className="notice notice-warning">{message.is_portal && message.client ? 'Test mode: the client reads an approved reply in their portal. The email about it is only simulated.' : 'Test mode: nothing is being sent. A reply is recorded as simulated and this message stays open.'}</p>}
                                <Textarea name="body" label="Reply" rows={8} defaultValue={message.draft_reply || ''} hint={message.client ? "The client's Team Leader approves it in the outbox before it is sent." : null} />
                                {message.client && message.documents.length ? (
                                    <details>
                                        <summary>Attach documents ({documents.length})</summary>
                                        <div className="check-grid">
                                            {message.documents.map((document) => <Checkbox key={document.value} checked={documents.includes(document.value)} onChange={(event) => setDocuments((current) => (event.target.checked ? [...current, document.value] : current.filter((item) => item !== document.value)))}>{document.label}</Checkbox>)}
                                        </div>
                                    </details>
                                ) : null}
                                <FilesInput audio={message.is_whatsapp} hint={message.is_whatsapp && message.client ? 'Sent by WhatsApp: photos up to 5 MB, voice notes up to 16 MB, documents up to 20 MB.' : undefined} />
                                <div className="inline-actions">
                                    <Button type="submit" icon={Send} loading={busy}>{message.client ? 'Send for approval' : 'Save reply'}</Button>
                                    <Button icon={Archive} variant="secondary" disabled={busy} onClick={() => act('close', {}, 'Message closed.')}>Close without a reply</Button>
                                </div>
                            </form>
                        ) : null}
                    </div>
                )}
            </Resource>
        </Drawer>
    );
}
