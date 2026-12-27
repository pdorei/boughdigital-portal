import React, { useState } from 'react';
import { Check, Download, X } from 'lucide-react';
import { decidePolicy } from '@/api/people';
import FormModal from '@/components/forms/FormModal';
import Button from '@/components/ui/Button';
import DetailList from '@/components/ui/DetailList';
import Drawer from '@/components/ui/Drawer';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useWorkspace } from '@/hooks/useWorkspace';
import { optionLabel } from '@/utils/options';

/** The text that waits for a Super Admin. The decision counts for exactly what is shown here. */
export default function PolicyReview({ policy, typeLabel, onClose, onDecided }) {
    const { options, workspaceSlug } = useWorkspace();
    const { busy, feedback, run } = useAction();
    const [declining, setDeclining] = useState(false);
    const draft = policy.waiting;
    const decide = (approve, note = null) => decidePolicy(workspaceSlug, policy.id, { approve, note, fingerprint: draft.fingerprint });

    async function approve() {
        const response = await run(() => decide(true));
        if (response) onDecided(response, 'Policy published.');
    }

    return (
        <Drawer
            title={draft.title}
            subtitle={draft.status === 'declined' ? 'Not approved' : 'Waits for a Super Admin'}
            busy={busy}
            onClose={onClose}
            footer={draft.can_decide ? <div className="inline-actions"><Button icon={X} variant="secondary" disabled={busy} onClick={() => setDeclining(true)}>Decline</Button><Button icon={Check} loading={busy} onClick={approve}>Approve and publish</Button></div> : null}
        >
            <div className="form-stack">
                <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
                {draft.note ? <p className="notice notice-warning">Reason: {draft.note}</p> : null}
                <DetailList single items={[
                    { label: 'Type', value: typeLabel(draft.type) },
                    { label: 'For', value: draft.audience.map((role) => optionLabel(options.workspace_roles, role)).join(', ') },
                    { label: 'Written by', value: draft.by || 'Unknown' },
                ]} />
                {draft.file ? <div><Button icon={Download} variant="secondary" href={draft.file.url}>{draft.file.name}</Button></div> : null}
                {draft.body ? <p className="preserve-lines">{draft.body}</p> : null}
            </div>
            {declining ? <FormModal title={`Decline "${draft.title}"?`} description="The published version stays as it is." fields={[{ name: 'note', label: 'Reason', type: 'textarea', maxLength: 500 }]} submitLabel="Decline" onClose={() => setDeclining(false)} onSubmit={async ({ note }) => onDecided(await decide(false, note), 'Policy declined.')} /> : null}
        </Drawer>
    );
}
