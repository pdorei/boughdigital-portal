import React from 'react';
import { getSalesHistory } from '@/api/clientProfile';
import Card from '@/components/ui/Card';
import FileLinks from '@/components/ui/FileLinks';
import Resource from '@/components/ui/Resource';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

/** What was said while this client was still a lead. */
export default function SalesHistory({ client }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const resource = useResource(() => getSalesHistory(workspaceSlug, client.id), [client.id]);

    return (
        <Card title="Before they were a client" flat>
            <Resource resource={resource} label="Loading messages">
                {(messages) => (messages.length ? (
                    <ul className="message-list">
                        {messages.map((message) => (
                            <li key={message.id} className={message.direction === 'out' ? 'is-out' : undefined}>
                                <p className="preserve-lines">{message.body}</p>
                                <FileLinks files={message.files} />
                                <small>{message.direction === 'out' ? message.by || 'Us' : client.name} · {formatDateTime(message.at)}{message.delivery === 'simulated' ? ' · Simulated, not sent' : ''}</small>
                            </li>
                        ))}
                    </ul>
                ) : <p className="muted">No earlier messages.</p>)}
            </Resource>
        </Card>
    );
}
