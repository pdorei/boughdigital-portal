import React, { useState } from 'react';
import { MessageSquare } from 'lucide-react';
import Button from '@/components/ui/Button';
import FormError from '@/components/forms/FormError';
import { getUpworkMessages } from '@/api/upwork';
import { useDateFormatter } from '@/hooks/useDateFormatter';

/** What Upwork reported after a proposal was sent. Messages are shown here only and are not kept. */
export default function ProposalActivity({ proposalId, activity }) {
    const { formatDateTime } = useDateFormatter();
    const [messages, setMessages] = useState(null);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);

    async function load() {
        setBusy(true);
        setError(null);
        try {
            setMessages((await getUpworkMessages(proposalId)).data);
        } catch (apiError) {
            setError(apiError.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <section className="drawer-section">
            <h3>On Upwork</h3>
            <p>
                {activity.replied_at ? `The client replied on ${formatDateTime(activity.replied_at)}. ` : 'No reply seen yet. '}
                {activity.state ? `Proposal: ${activity.state}. ` : ''}
                {activity.contract ? `Contract: ${activity.contract.toLowerCase()}.` : ''}
            </p>
            {activity.has_room ? <Button variant="secondary" icon={MessageSquare} onClick={load} disabled={busy}>{busy ? 'Reading...' : 'Read messages'}</Button> : null}
            <FormError message={error} />
            {messages?.length === 0 ? <p className="field-hint">There are no messages.</p> : null}
            {messages?.length ? (
                <ul className="plain-list">
                    {messages.map((item) => <li key={item.id}><strong>{item.from}</strong> <span className="muted text-sm">{formatDateTime(item.at, '')}</span><p className="keep-lines">{item.text}</p></li>)}
                </ul>
            ) : null}
            {messages ? <p className="field-hint">Answer on Upwork. The portal does not send or store messages.</p> : null}
        </section>
    );
}
