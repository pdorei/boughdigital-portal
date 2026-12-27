import React, { useState } from 'react';
import { Send } from 'lucide-react';
import { getRequests, sendRequest } from '@/api/clientPortal';
import Textarea from '@/components/forms/Textarea';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { usePortalClient } from '@/hooks/usePortalClient';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

export default function Requests() {
    const { can } = usePermissions();
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { clientId, clientName } = usePortalClient();
    const { busy, feedback, run } = useAction();
    const resource = useResource(() => getRequests(workspaceSlug, clientId));
    const [body, setBody] = useState('');

    async function submit(event) {
        event.preventDefault();
        const response = await run(() => sendRequest(workspaceSlug, clientId, body), 'Request sent. We will get back to you.');
        if (response) {
            resource.setData(response.data);
            setBody('');
        }
    }

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={clientName || workspaceName} title="Requests" description="Ask for something new, or tell us about a change. What you ask by email or WhatsApp shows here too." />
            {can('portal.requests.create') ? <Card padded><form className="form-stack" onSubmit={submit}><Textarea label="Your request" rows={5} value={body} onChange={(event) => setBody(event.target.value)} /><div><Button type="submit" icon={Send} loading={busy} disabled={!body.trim()}>Send request</Button></div></form></Card> : null}
            <Card title="Earlier requests" padded>
                <Resource resource={resource} label="Loading requests">
                    {(rows) => (rows.length ? <ul className="list">{rows.map((row, index) => <li className="list-row" key={row.id}><span><span className="preserve-lines">{row.body}</span><span className="cell-sub">{row.channel} from {row.from}, {formatDateTime(row.at)}</span>{row.answer ? <details open={index === 0}><summary>Our answer, {formatDateTime(row.answer.at)}</summary><p className="notice preserve-lines">{row.answer.body}</p></details> : null}</span><Badge status={row.status === 'Answered' ? 'done' : 'pending'}>{row.status}</Badge></li>)}</ul> : <p className="muted">There are no requests yet.</p>)}
                </Resource>
            </Card>
        </div>
    );
}
