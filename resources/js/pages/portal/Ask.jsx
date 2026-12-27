import React, { useState } from 'react';
import { CircleHelp, Send } from 'lucide-react';
import { askQuestion, getAnswers } from '@/api/clientPortal';
import Input from '@/components/forms/Input';
import PageHeader from '@/components/layout/PageHeader';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { usePortalClient } from '@/hooks/usePortalClient';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

const EXAMPLES = ['Which articles do best?', 'What is being published this month?', 'Which keywords improved?', 'What is waiting for my review?'];

export default function Ask({ base }) {
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { clientId, clientName } = usePortalClient();
    const { busy, feedback, run } = useAction();
    const resource = useResource(() => getAnswers(workspaceSlug, clientId));
    const [question, setQuestion] = useState('');

    async function submit(event) {
        event.preventDefault();
        const response = await run(() => askQuestion(workspaceSlug, clientId, question));
        if (response) {
            resource.setData([...(resource.data || []), response.data]);
            setQuestion('');
        }
    }

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={clientName || workspaceName} title="Ask Bough" description="Questions about your pieces, their traffic, your keywords and reports. Answers use your own records only." />
            <Card padded>
                <Resource resource={resource} label="Loading answers">
                    {(answers) => (
                        <div className="form-stack">
                            {answers.length ? (
                                <ul className="message-list">
                                    {answers.map((item) => (
                                        <React.Fragment key={item.id}>
                                            <li className="is-out"><p>{item.question}</p></li>
                                            <li><p className="preserve-lines">{item.answer}</p>{item.sources?.length ? <small>From: {item.sources.map((source, index) => <React.Fragment key={`${source.path}-${source.label}`}>{index ? ', ' : ''}<a className="link" href={`${base}/${source.path}`}>{source.label}</a></React.Fragment>)}</small> : null}</li>
                                        </React.Fragment>
                                    ))}
                                </ul>
                            ) : <div className="inline-actions">{EXAMPLES.map((example) => <Button variant="secondary" key={example} onClick={() => setQuestion(example)}>{example}</Button>)}</div>}
                            <form className="form-stack" onSubmit={submit}>
                                <Input icon={CircleHelp} label="Your question" value={question} maxLength={1000} onChange={(event) => setQuestion(event.target.value)} />
                                <div><Button type="submit" icon={Send} loading={busy} disabled={!question.trim()}>Ask</Button></div>
                            </form>
                        </div>
                    )}
                </Resource>
            </Card>
        </div>
    );
}
