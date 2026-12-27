import React, { useState } from 'react';
import { FileText, MessageCircleQuestion, Type, Upload } from 'lucide-react';
import { answerQuestionnaire, getQuestionnaire, getReports, reportUrl, sendFile } from '@/api/clientPortal';
import { FILE_TYPES } from '@/components/forms/FilesInput';
import FormModal from '@/components/forms/FormModal';
import QuestionnaireModal from '@/components/forms/QuestionnaireModal';
import PageHeader from '@/components/layout/PageHeader';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePortalClient } from '@/hooks/usePortalClient';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

export default function ClientReports() {
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { clientId, clientName } = usePortalClient();
    const { busy, feedback, notify, run } = useAction();
    const [questions, setQuestions] = useState(null);
    const [sending, setSending] = useState(false);
    const resource = useResource(() => getReports(workspaceSlug, clientId));
    const canSend = Boolean(resource.response?.can?.upload);

    async function openQuestions() {
        const response = await run(() => getQuestionnaire(workspaceSlug, clientId));
        if (response) setQuestions(response.data);
    }

    async function answer(values) {
        await answerQuestionnaire(workspaceSlug, clientId, values);
        setQuestions(null);
        notify('Thank you. Your answers are saved.');
    }

    async function send(values) {
        const form = new FormData();
        form.set('file', values.file);
        if (values.title) form.set('title', values.title);
        const response = await sendFile(workspaceSlug, clientId, form);
        resource.setData(response.data);
        setSending(false);
        notify('File sent. Your account lead has been told.');
    }

    const list = (rows) => (
        <ul className="list">
            {rows.map((row) => (
                <li className="list-row" key={row.id}>
                    {row.uploaded ? <a className="client-link" href={reportUrl(workspaceSlug, clientId, row.id)}>{row.title}</a> : <a className="client-link" href={row.url} target="_blank" rel="noopener noreferrer">{row.title}</a>}
                    <span className="muted">{formatDate(row.at)}</span>
                </li>
            ))}
        </ul>
    );

    return (
        <div className="page-stack">
            <PageHeader eyebrow={clientName || workspaceName} title="Reports" description="Reports and documents we have shared with you." />
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading reports">
                {(all) => {
                    const shared = all.filter((row) => !row.yours);
                    const sent = all.filter((row) => row.yours);

                    return (
                        <>
                            <Card padded>{shared.length ? list(shared) : <EmptyState icon={FileText} title="No reports yet" copy="Reports appear here when we share them." />}</Card>
                            {canSend ? (
                                <Card title="About your business" padded action={<Button icon={MessageCircleQuestion} variant="secondary" disabled={busy} onClick={openQuestions}>Answer questions</Button>}>
                                    <p className="muted">Your answers help us write in the right way for your customers. You can change them at any time.</p>
                                </Card>
                            ) : null}
                            {canSend || sent.length ? (
                                <Card title="Files you sent us" padded action={canSend ? <Button icon={Upload} variant="secondary" onClick={() => setSending(true)}>Send a file</Button> : null}>
                                    {sent.length ? list(sent) : <p className="muted">No files yet. Send us your brand guidelines, photos or other documents here.</p>}
                                </Card>
                            ) : null}
                        </>
                    );
                }}
            </Resource>
            {questions ? <QuestionnaireModal sections={questions} description="Answer what you can. You do not need to fill in everything." onClose={() => setQuestions(null)} onSave={answer} /> : null}
            {sending ? (
                <FormModal title="Send a file" description="PDF, Word, Excel, PowerPoint, text or image, up to 20 MB. Only you and our team can open it." submitLabel="Send file" fields={[
                    { name: 'file', label: 'File', type: 'file', icon: FileText, required: true, accept: FILE_TYPES },
                    { name: 'title', label: 'Title (optional)', icon: Type, maxLength: 200, placeholder: 'Defaults to the file name' },
                ]} onClose={() => setSending(false)} onSubmit={send} />
            ) : null}
        </div>
    );
}
