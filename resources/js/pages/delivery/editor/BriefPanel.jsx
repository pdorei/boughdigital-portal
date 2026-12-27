import React, { useState } from 'react';
import { CalendarDays, Copy, Download, FileText, Hash, Link, MessageCircleQuestion, Pencil, Search, UserRound } from 'lucide-react';
import { askClientForInput, assignWriter, createGoogleDoc, getGeneration, pieceWordUrl, saveBrief } from '@/api/delivery';
import AssignWriterModal from '@/components/delivery/AssignWriterModal';
import GenerateButton from '@/components/delivery/GenerateButton';
import FormModal from '@/components/forms/FormModal';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import DetailList from '@/components/ui/DetailList';
import Modal from '@/components/ui/Modal';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import { copyText } from '@/utils/copyText';
import { formatNumber } from '@/utils/formatNumber';
import { BRIEF_PARTS as TEXTS } from '@/pages/delivery/editor/briefParts';
import { optionLabel } from '@/utils/options';


const LINKS = { brief_doc_url: 'Brief document', draft_doc_url: 'Draft document' };
const DOCS = { brief_doc_url: ['brief', 'Google Doc of the brief'], draft_doc_url: ['draft', 'Google Doc of the text'] };
const PROCESS = [['brief', 'What the brief needs'], ['steps', 'Steps'], ['delivered_as', 'Delivered as'], ['quality_check', 'Quality check']];

export default function BriefPanel({ piece, busy, act, workspaceSlug, notify, generate, running, hasText, onUpdated }) {
    const { options } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const [modal, setModal] = useState(null);
    const filled = Object.entries(TEXTS).filter(([key]) => piece.brief[key]);

    const lastDraft = piece.generations.find((run) => run.kind === 'draft');

    async function open(kind, action) {
        const response = await act(action);
        if (response) setModal({ kind, data: response.data });
    }

    return (
        <div className="form-stack">
            <DetailList single items={[
                { label: 'Type', value: piece.content_type ? optionLabel(options.content_types, piece.content_type) : 'Not set' },
                { label: 'Due', value: formatDate(piece.due_date, 'Not set') },
                { label: 'Words', value: piece.word_target ? formatNumber(piece.word_target) : 'No target' },
                { label: 'Main keyword', value: piece.primary_keyword || 'Not set' },
                { label: 'Expected searches', value: piece.expected_volume === null ? 'Not set' : `${formatNumber(piece.expected_volume)} a month` },
                ...Object.entries(LINKS).filter(([key]) => piece[key]).map(([key, label]) => ({ label, value: <a className="link" href={piece[key]} target="_blank" rel="noopener noreferrer">Open</a> })),
                ...filled.map(([key, label]) => ({ label, value: <span className="preserve-lines">{piece.brief[key]}</span>, block: true })),
            ]} />
            {!filled.length ? <p className="muted">The brief is empty.</p> : null}
            {piece.process && PROCESS.some(([key]) => piece.process[key]) ? (
                <details className="notice">
                    <summary>How we make this type</summary>
                    <DetailList single items={PROCESS.filter(([key]) => piece.process[key]).map(([key, label]) => ({ label, value: <span className="preserve-lines">{piece.process[key]}</span>, block: true }))} />
                </details>
            ) : null}
            <div className="inline-actions">
                <Button icon={Download} variant="secondary" href={pieceWordUrl(workspaceSlug, piece.id)}>Download as Word</Button>
                {piece.google_docs ? Object.entries(DOCS).filter(([key]) => !piece[key]).map(([key, [kind, label]]) => <Button key={key} icon={FileText} variant="secondary" loading={busy} onClick={() => act(() => createGoogleDoc(workspaceSlug, piece.id, kind), 'Google Doc created.')}>{label}</Button>) : null}
            </div>
            {piece.can.manage ? (
                <div className="inline-actions">
                    <Button icon={Pencil} variant="secondary" disabled={busy} onClick={() => setModal({ kind: 'edit' })}>Edit brief</Button>
                    {piece.ai_available ? <GenerateButton kind="brief" exists={filled.length > 0} running={running('brief')} busy={busy} onGenerate={(replace) => generate('brief', replace)} /> : null}
                    {piece.brief.client_data ? <Button icon={MessageCircleQuestion} variant="secondary" disabled={busy} onClick={() => setModal({ kind: 'ask' })}>Ask the client</Button> : null}
                </div>
            ) : null}
            {piece.can.draft && piece.ai_available ? <div><GenerateButton kind="draft" exists={hasText} running={running('draft')} busy={busy} onGenerate={(replace) => generate('draft', replace)} /></div> : null}
            {!piece.ai_available && (piece.can.manage || piece.can.draft) ? <p className="muted text-sm">Claude is not connected, so the brief and the text are written by hand.</p> : null}
            {lastDraft?.placed === false ? (
                <div className="notice notice-warning">
                    <p>{lastDraft.message}</p>
                    <Button variant="secondary" disabled={busy} onClick={() => open('draft', () => getGeneration(workspaceSlug, lastDraft.id))}>Read the draft</Button>
                </div>
            ) : null}
            {piece.can.manage && piece.can.assign ? (
                <>
                    <Select label="Writer" value={piece.writer?.id || ''} disabled={busy} onChange={(event) => act(() => assignWriter(workspaceSlug, piece.id, Number(event.target.value)), 'Writer assigned.')} options={[{ value: '', label: 'Choose a writer', disabled: true }, ...piece.writers]} />
                    <div><Button icon={UserRound} variant="secondary" disabled={busy} onClick={() => setModal({ kind: 'match' })}>Find the best match</Button></div>
                </>
            ) : null}
            {modal?.kind === 'edit' ? (
                <FormModal
                    title="Edit brief"
                    wide
                    fields={[
                        { name: 'content_type', label: 'Type', type: 'select', value: piece.content_type, options: [{ value: '', label: 'Not set' }, ...options.content_types.filter((type) => type.is_active || type.value === piece.content_type)], half: true },
                        { name: 'word_target', label: 'Word target', type: 'number', min: 1, icon: Hash, value: piece.word_target, half: true },
                        { name: 'due_date', label: 'Due date', type: 'date', icon: CalendarDays, value: piece.due_date, half: true },
                        { name: 'primary_keyword', label: 'Main keyword', icon: Search, value: piece.primary_keyword, half: true },
                        { name: 'expected_volume', label: 'Expected searches a month', type: 'number', min: 0, icon: Hash, value: piece.expected_volume, half: true },
                        ...Object.entries(LINKS).map(([name, label]) => ({ name, label: `${label} link`, type: 'url', icon: Link, placeholder: 'https://', value: piece[name], half: true })),
                        { name: 'secondary_keywords', label: 'Other keywords, one per line', type: 'textarea', rows: 3, value: piece.secondary_keywords.join('\n') },
                        ...Object.entries(TEXTS).map(([name, label]) => ({ name, label, type: 'textarea', rows: name === 'outline' ? 8 : 3, value: piece.brief[name] })),
                    ]}
                    onClose={() => setModal(null)}
                    onSubmit={async ({ content_type, word_target, due_date, primary_keyword, secondary_keywords, expected_volume, brief_doc_url, draft_doc_url, ...brief }) => {
                        let failure = null;
                        const keywords = (secondary_keywords || '').split('\n').map((line) => line.trim()).filter(Boolean);
                        await act(() => saveBrief(workspaceSlug, piece.id, { content_type, word_target, due_date, primary_keyword, expected_volume, brief_doc_url: brief_doc_url || null, draft_doc_url: draft_doc_url || null, secondary_keywords: keywords, brief }).catch((error) => { failure = error; throw error; }), 'Brief saved.');
                        if (failure) throw failure;
                        setModal(null);
                    }}
                />
            ) : null}
            {modal?.kind === 'ask' ? (
                <FormModal
                    title="Ask the client"
                    description="The email waits in the outbox until the client's Team Leader approves it."
                    wide
                    submitLabel="Add to outbox"
                    fields={[{ name: 'questions', label: 'What do you need from them?', type: 'textarea', rows: 7, value: piece.brief.client_data, required: true }]}
                    onClose={() => setModal(null)}
                    onSubmit={async ({ questions }) => {
                        let failure = null;
                        await act(() => askClientForInput(workspaceSlug, piece.id, questions).catch((error) => { failure = error; throw error; }), 'The email waits in the outbox.');
                        if (failure) throw failure;
                        setModal(null);
                    }}
                />
            ) : null}
            {modal?.kind === 'draft' ? (
                <Modal title="Claude's draft" description="It was not put in the editor. Copy what is useful and check every fact." wide onClose={() => setModal(null)} footer={<Button icon={Copy} onClick={() => copyText(modal.data.result.text, notify)}>Copy the draft</Button>}>
                    <p className="notice preserve-lines">{modal.data.result?.text}</p>
                </Modal>
            ) : null}
            {modal?.kind === 'match' ? (
                <AssignWriterModal pieceId={piece.id} title={piece.title} currentId={piece.writer?.id} onClose={() => setModal(null)} onAssigned={(writer, updated) => { setModal(null); onUpdated(updated); notify(`Assigned to ${writer.name}.`); }} />
            ) : null}
        </div>
    );
}
