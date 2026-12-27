import React, { useState } from 'react';
import { Star } from 'lucide-react';
import { answerSurvey, getSurvey } from '@/api/clientPortal';
import Textarea from '@/components/forms/Textarea';
import PageHeader from '@/components/layout/PageHeader';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { usePortalClient } from '@/hooks/usePortalClient';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

function Choices({ name, legend, options, value, onChange }) {
    return (
        <fieldset className="choice-group">
            <legend>{legend}</legend>
            <div>{options.map((option) => <label key={option.value} className={value === option.value ? 'is-chosen' : undefined}><input type="radio" name={name} checked={value === option.value} onChange={() => onChange(option.value)} />{option.label}</label>)}</div>
        </fieldset>
    );
}

export default function Survey() {
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { clientId, clientName } = usePortalClient();
    const { busy, feedback, run } = useAction();
    const resource = useResource(() => getSurvey(workspaceSlug, clientId));
    const [nps, setNps] = useState(null);
    const [answers, setAnswers] = useState({});
    const [comment, setComment] = useState('');
    const [sent, setSent] = useState(false);

    async function submit(event) {
        event.preventDefault();
        const response = await run(() => answerSurvey(workspaceSlug, clientId, { nps, answers, comment: comment || null }));
        if (response) {
            setSent(true);
            resource.setData(response.data);
        }
    }

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={clientName || workspaceName} title="Survey" description="It takes about two minutes." />
            <Card padded>
                <Resource resource={resource} label="Loading survey">
                    {(survey) => (survey.open ? (
                        <form className="page-stack" onSubmit={submit}>
                            <Choices name="nps" legend="How likely are you to recommend us? 0 is not at all, 10 is very likely." options={Array.from({ length: 11 }, (_, value) => ({ value, label: String(value) }))} value={nps} onChange={setNps} />
                            {Object.entries(survey.questions).map(([key, label]) => <Choices key={key} name={key} legend={label} options={Object.entries(survey.answers).map(([value, text]) => ({ value, label: text }))} value={answers[key]} onChange={(value) => setAnswers({ ...answers, [key]: value })} />)}
                            <Textarea label="Anything else? (optional)" rows={4} value={comment} onChange={(event) => setComment(event.target.value)} />
                            <div><Button type="submit" loading={busy} disabled={nps === null || Object.keys(survey.questions).some((key) => !answers[key])}>Send answers</Button></div>
                        </form>
                    ) : <EmptyState icon={Star} title={sent ? 'Thank you' : 'No survey right now'} copy={sent ? 'Your answers went to your account lead.' : 'We ask at most once every six months.'} />)}
                </Resource>
            </Card>
        </div>
    );
}
