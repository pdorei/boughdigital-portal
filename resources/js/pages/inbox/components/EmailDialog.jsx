import React from 'react';
import { Check, Send } from 'lucide-react';
import { actOnEmail, editEmail } from '@/api/inbox';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import FileLinks from '@/components/ui/FileLinks';
import Modal from '@/components/ui/Modal';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';

const isWhatsApp = (email) => email?.channel === 'whatsapp';

export const TEST_MODE = 'Test mode: no emails or WhatsApp messages are being sent to clients. They are recorded as "Simulated, not sent".';

export const DELIVERY = { whatsapp_partly: 'The text was sent, but not every file. Check WhatsApp.' };

/** The fields of an email to a client. The attachments it already has can be unticked. */
export const emailFields = (email = {}) => [
    ...(isWhatsApp(email) ? [] : [{ name: 'to', label: 'To', type: 'email', value: email.to, required: true }, { name: 'subject', label: 'Subject', value: email.subject, required: true }]),
    { name: 'body', label: isWhatsApp(email) ? 'WhatsApp message' : 'Email', type: 'textarea', rows: 10, value: email.body },
    ...(email.attachments || []).map((file) => ({ name: `keep_${file.id}`, label: `Attach ${file.name}`, type: 'checkbox', value: true })),
    // An invoice shows the amount, and the Team Leader who reads this may not see it.
    ...(email.is_reminder ? [] : [{ name: 'files', label: email.attachments?.length ? 'Add files' : 'Attach files (optional)', type: 'files', audio: isWhatsApp(email), hint: 'Saved in the documents of this client. Up to 10 files of 20 MB.' }]),
];

/** Reads, approves, edits or holds one email. `run`, `busy` and `notify` come from useAction of the page. */
export default function EmailDialog({ modal, setModal, busy, run, notify, onSaved }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { email, type } = modal;
    const close = () => setModal(null);

    // What test mode did, in one sentence for the person who clicked.
    const outcome = (sent) => ({ data }) => {
        if (data.status === 'cancelled') return `Nothing was sent. ${data.held_reason}`;
        if (data.status !== 'simulated') return sent;

        return data.portal_at ? 'Simulated, not sent. The client can read this answer in their portal.' : 'Simulated, not sent. The client did not receive anything.';
    };

    async function act(action, message, data = {}) {
        const response = await run(() => actOnEmail(workspaceSlug, email.id, action, data), message);
        if (response) {
            onSaved(response.data);
            setModal((current) => (current?.email ? { ...current, email: response.data } : current));
        }
    }

    if (type === 'edit') {
        return (
            <FormModal title={isWhatsApp(email) ? 'Edit WhatsApp message' : 'Edit email'} description={email.is_reminder ? 'A change cancels both approvals. Leave the amount out.' : 'A change cancels an earlier approval.'} wide fields={emailFields(email)} onClose={close} onSubmit={async (values) => {
                const kept = email.attachments.filter((file) => values[`keep_${file.id}`]).map((file) => file.id);
                const data = Object.fromEntries(Object.entries(values).filter(([name]) => !name.startsWith('keep_')));
                const response = await editEmail(workspaceSlug, email.id, { ...data, document_ids: kept, no_documents: kept.length === 0 });
                close();
                notify('Saved. It needs approval.');
                onSaved(response.data);
            }} />
        );
    }
    if (type === 'hold') {
        return (
            <FormModal title="Hold this email?" description="It stays in the outbox and cannot be sent until it is approved again." fields={[{ name: 'reason', label: 'Reason (optional)' }]} submitLabel="Hold" onClose={close} onSubmit={async (values) => {
                const response = await actOnEmail(workspaceSlug, email.id, 'hold', values);
                close();
                notify('Email held.');
                onSaved(response.data);
            }} />
        );
    }

    // What was on the screen is what gets approved. The server refuses when the text changed since.
    const seen = { content_hash: email.content_hash };

    return (
        <Modal
            title={email.subject}
            description={`${isWhatsApp(email) ? 'WhatsApp to' : 'To'} ${email.to}, for ${email.client.name}. Written by ${email.created_by}.`}
            wide
            busy={busy}
            onClose={close}
            footer={(
                <>
                    {email.can.approve_first ? <Button icon={Check} variant="accent" loading={busy} onClick={() => act('approve-first', outcome('Approved. The Team Leader decides now.'), seen)}>Approve for the Team Leader</Button> : null}
                    {email.can.approve ? <Button icon={Check} variant={email.can.approve_send ? 'secondary' : 'accent'} disabled={busy} onClick={() => act('approve', outcome(email.live ? 'Approved. It can now be sent.' : 'Approved for test mode. It needs a new approval before it can really be sent.'), seen)}>Approve only</Button> : null}
                    {email.can.approve_send ? <Button icon={Send} variant="accent" loading={busy} onClick={() => act('approve', outcome('Approved and sent.'), { ...seen, send: true })}>{email.live ? 'Approve and send' : 'Approve and simulate'}</Button> : null}
                    {email.can.send ? <Button icon={Send} loading={busy} onClick={() => act('send', outcome('Sent.'))}>{email.live ? 'Send now' : 'Simulate sending'}</Button> : null}
                </>
            )}
        >
            <div className="form-stack">
                <div className="inline-actions"><Badge status={email.status}>{email.status_label}</Badge></div>
                {DELIVERY[email.delivery] ? <p className="notice notice-warning">{DELIVERY[email.delivery]}</p> : null}
                {email.status === 'simulated' ? <p className="notice notice-warning">{email.portal_at ? 'The email was simulated, not sent. The client can read this answer in their portal.' : 'Simulated, not sent. The client did not receive this.'} It only leaves once real sending is on and {email.is_reminder ? 'a Super Admin and then ' : ''}the client's Team Leader approves it again.</p> : null}
                {!email.live && !['simulated', 'sent', 'cancelled'].includes(email.status) ? <p className="notice notice-warning">{TEST_MODE}</p> : null}
                {email.held_reason ? <p className="notice notice-info">{email.held_reason}</p> : null}
                {email.is_reminder && !['sent', 'simulated', 'cancelled'].includes(email.status) ? (
                    <ol className="list" aria-label="Approvals">
                        <li className="list-row"><span>1. Super Admin</span><span className="muted text-sm">{email.first_approval ? `${email.first_approval.by || 'Approved'}, ${formatDateTime(email.first_approval.at)}` : 'Waiting'}</span></li>
                        <li className="list-row"><span>2. {email.team_leader || 'Team Leader'}</span><span className="muted text-sm">{email.approval ? `${email.approval.by}, ${formatDateTime(email.approval.at)}` : email.first_approval ? 'Waiting' : 'After the Super Admin'}</span></li>
                    </ol>
                ) : null}
                <p className="notice preserve-lines">{email.body}</p>
                <FileLinks files={email.attachments} />
                {!email.approval && !['sent', 'simulated', 'cancelled', 'owner_review'].includes(email.status) && !email.can.approve ? <p className="muted text-sm">{email.team_leader ? `Only ${email.team_leader} can approve this email.` : `${email.team_leader_problem} An Admin has to choose one on the client. Only they can approve its emails.`}</p> : null}
            </div>
        </Modal>
    );
}
