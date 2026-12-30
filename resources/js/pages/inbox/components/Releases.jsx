import React, { useState } from 'react';
import { Check, X } from 'lucide-react';
import { decideRelease, getReleases } from '@/api/inbox';
import FormModal from '@/components/forms/FormModal';
import Button from '@/components/ui/Button';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useLive } from '@/hooks/useLive';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

const KINDS = { survey: 'Survey', document: 'Document', task: 'Task', calendar: 'Planned content' };

/** What waits for a Team Leader before the client can see it in the portal. Hidden when there is nothing. */
export default function Releases({ base }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDate, formatDateTime } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const [declining, setDeclining] = useState(null);
    const resource = useResource(() => getReleases(workspaceSlug));
    useLive('outbox', resource.reload);
    const rows = resource.data || [];

    async function release(row) {
        await run(() => decideRelease(workspaceSlug, row.id, true, null, row.content_hash), `${row.client.name} can see it now.`);
        // Also after a refusal: the plan may have changed since it was read.
        resource.reload();
    }

    return (
        <>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {resource.error ? <p className="muted text-sm">{resource.error}</p> : null}
            {rows.length ? (
                <section aria-label="Waiting to be shown to clients">
                    <h3 className="section-title">Waiting to be shown to clients</h3>
                    <ul className="list">
                        {rows.map((row) => (
                            <li className="list-row" key={row.id}>
                                <span>
                                    <strong>{row.label}</strong>
                                    <span className="cell-sub">{KINDS[row.type]} for <a className="link" href={`${base}/clients/${row.client.slug}`}>{row.client.name}</a>. Asked by {row.requested_by}, {formatDateTime(row.created_at)}</span>
                                    {row.entries ? (
                                        <details open>
                                            <summary>{row.entries.length === 1 ? '1 entry the client cannot see yet' : `${row.entries.length} entries the client cannot see yet`}</summary>
                                            <ul className="list">
                                                {row.entries.map((entry) => <li key={entry.id}>{entry.title}<span className="cell-sub">{[entry.keyword ? `Keyword: ${entry.keyword}` : null, formatDate(entry.date, 'No date')].filter(Boolean).join(' · ')}</span></li>)}
                                            </ul>
                                        </details>
                                    ) : null}
                                    {row.can.decide ? null : <span className="cell-sub">{row.problem ? `On hold. ${row.problem}` : `Only ${row.team_leader} can release it.`}</span>}
                                </span>
                                {row.can.decide ? (
                                    <span className="inline-actions">
                                        <Button icon={Check} variant="accent" disabled={busy} onClick={() => release(row)}>Release</Button>
                                        <Button icon={X} variant="secondary" disabled={busy} onClick={() => setDeclining(row)}>Decline</Button>
                                    </span>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                </section>
            ) : null}
            {declining ? (
                <FormModal title={`Decline "${declining.label}"?`} description="The client will not see it. The person who asked is told." fields={[{ name: 'note', label: 'Reason (optional)', type: 'textarea' }]} submitLabel="Decline" onClose={() => setDeclining(null)} onSubmit={async ({ note }) => {
                    await decideRelease(workspaceSlug, declining.id, false, note);
                    setDeclining(null);
                    notify('Declined.');
                    resource.reload();
                }} />
            ) : null}
        </>
    );
}
