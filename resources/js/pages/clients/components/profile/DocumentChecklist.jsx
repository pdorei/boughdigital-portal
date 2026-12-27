import React, { useEffect, useState } from 'react';
import { BadgeCheck, FileText, Plus, Settings2, Sparkles } from 'lucide-react';
import { addDocumentType, draftDocument, getChecklist, makeQuestionnaireDocument, saveDraftedDocument, updateDocumentType, verifyDocumentType } from '@/api/clientProfile';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { isRunning, useGeneration } from '@/hooks/useGeneration';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

/** What we need from or for a client, and which documents already cover it. */
export default function DocumentChecklist({ client, version, onSaved = null }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, notify, run } = useAction();
    const [adding, setAdding] = useState(false);
    const [draft, setDraft] = useState(null);
    const [extra, setExtra] = useState(null);
    const resource = useResource(() => getChecklist(workspaceSlug, client.id).then((response) => { setExtra(response); return response; }), [client.id, version]);

    // The content strategy takes minutes, so it is written in the background and stays here until it is saved.
    const strategy = extra?.strategy;
    const { follow } = useGeneration(workspaceSlug, (answer) => {
        notify(answer.message, answer.status === 'done' ? 'success' : 'error');
        resource.reload();
    });
    useEffect(() => { if (isRunning(strategy)) follow(strategy); }, [strategy, follow]);
    const strategyType = resource.data?.find((type) => type.prompt === 'documents.content_strategy');

    async function generate(type) {
        notify(`Claude is writing "${type.name}". This can take a minute.`);
        const response = await run(() => draftDocument(workspaceSlug, client.id, type.id));
        if (response?.data.generation) {
            notify('Claude is writing the content strategy, a few sections at a time. You can leave this page.');
            resource.reload();
        } else if (response) setDraft({ type, ...response.data });
    }

    async function fromAnswers() {
        const response = await run(() => makeQuestionnaireDocument(workspaceSlug, client.id), 'Document made from the answers under Profile.');
        if (response) {
            resource.reload();
            onSaved?.();
        }
    }

    async function verify(type) {
        const response = await run(() => verifyDocumentType(workspaceSlug, client.id, type.id), `${type.name} approved.`);
        if (response) resource.setData(response.data);
    }

    return (
        <Card title="Checklist" flat action={can('documents.create') ? <Button icon={Plus} variant="secondary" onClick={() => setAdding(true)}>Add type</Button> : null}>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {strategy && strategyType ? (
                <div className="list-row list-row-center">
                    <span><strong>{isRunning(strategy) ? 'Claude is writing the content strategy' : strategy.status === 'done' ? 'A content strategy is ready to check' : 'The content strategy was not finished'}</strong><span className="cell-sub">{strategy.message}</span></span>
                    {strategy.result?.text ? <Button variant="secondary" onClick={() => setDraft({ type: strategyType, text: strategy.result.text, notes: [...strategy.result.notes, ...strategy.result.missing] })}>Open the draft</Button> : null}
                </div>
            ) : null}
            <Resource resource={resource} label="Loading checklist">
                {(types) => (
                    <ul className="list">
                        {types.map((type) => (
                            <li className="list-row list-row-center" key={type.id}>
                                <span><strong>{type.name}</strong><span className="cell-sub">{type.documents.length ? type.documents.map((item) => item.title).join(', ') : type.method}{type.verified ? '' : ' · Not approved yet'}</span></span>
                                <span className="inline-actions">
                                    {!type.verified && can('settings.update') ? <Button icon={BadgeCheck} variant="ghost" disabled={busy} aria-label={`Approve ${type.name}`} onClick={() => verify(type)}>Approve</Button> : null}
                                    <Badge status={type.documents.length ? 'done' : 'pending'}>{type.documents.length ? 'Have it' : 'Missing'}</Badge>
                                    {type.from_answers ? (can('delivery.workflow.manage') || can('settings.update') ? <RowActions label={`Open actions for ${type.name}`} actions={[{ label: 'Make from the answers', icon: FileText, disabled: busy, onClick: fromAnswers }]} /> : null) : extra?.can.draft || extra?.can.approve ? <RowActions label={`Open actions for ${type.name}`} actions={[
                                        extra.can.draft ? { label: 'Generate with AI', icon: Sparkles, disabled: busy, onClick: () => generate(type) } : null,
                                        extra.can.approve ? { label: 'Choose the prompt', icon: Settings2, onClick: () => setDraft({ type, choosing: true }) } : null,
                                    ]} /> : null}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </Resource>
            {draft?.choosing ? (
                <FormModal title={`Prompt for ${draft.type.name}`} description="It applies to every client of this workspace." wide fields={[
                    { name: 'prompt', label: 'Prompt', type: 'select', value: draft.type.prompt, options: extra.prompts },
                    { name: 'instructions', label: 'Own instructions', type: 'textarea', rows: 8, maxLength: 5000, value: draft.type.instructions, hint: 'Used when you choose "Own instructions". Say what the document should contain and in which order. Client details, keywords and the home page are added by themselves.' },
                ]} onClose={() => setDraft(null)} onSubmit={async (values) => { const response = await updateDocumentType(workspaceSlug, client.id, draft.type.id, values); setDraft(null); resource.setData(response.data); notify('Prompt saved.'); }} />
            ) : null}
            {draft?.text ? (
                <FormModal
                    title={draft.type.name}
                    description="Written by Claude. Check every fact and correct it here. It is saved as a Word file that only staff can see until you share it."
                    wide
                    fields={[{ name: 'title', label: 'Title', value: `${draft.type.name}: ${client.name}`, required: true, maxLength: 200 }, { name: 'text', label: 'Text', type: 'textarea', rows: 18, value: draft.text }]}
                    submitLabel="Save as document"
                    onClose={() => setDraft(null)}
                    onSubmit={async (values) => { const response = await saveDraftedDocument(workspaceSlug, client.id, draft.type.id, values); resource.setData(response.data); setDraft(null); notify('Document saved.'); onSaved?.(); }}
                >
                    <ul className="plain-list muted">{draft.notes.map((note) => <li key={note}>{note}</li>)}</ul>
                </FormModal>
            ) : null}
            {adding ? (
                <FormModal title="Add a document type" description="It applies to every client of this workspace. An Admin approves new types." fields={[
                    { name: 'name', label: 'Name', icon: FileText, required: true, maxLength: 120 }, { name: 'method', label: 'How we get it', icon: FileText, maxLength: 120 },
                ]} onClose={() => setAdding(false)} onSubmit={async (values) => { const response = await addDocumentType(workspaceSlug, client.id, values); resource.setData(response.data); setAdding(false); notify('Document type added.'); }} />
            ) : null}
        </Card>
    );
}
