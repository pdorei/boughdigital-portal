import React, { useState } from 'react';
import { Link2, Plus, Trash2 } from 'lucide-react';
import { saveModule } from '@/api/people';
import FormModal from '@/components/forms/FormModal';
import Textarea from '@/components/forms/Textarea';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';
import { FORMATS } from '@/pages/people/training/DraftModule';

const AREAS = [['structure', 'Structure'], ['grammar', 'Grammar'], ['eeat', 'E-E-A-T'], ['uniqueness', 'Uniqueness'], ['brief', 'Brief']].map(([value, label]) => ({ value, label }));
const SLIDE_BREAK = '\n---\n';

const blank = () => ({ key: Math.random(), question: '', answers: '', correct: 0 });

export default function ModuleEditor({ module, onClose, onSaved }) {
    const { workspaceSlug } = useWorkspace();
    const verifies = usePermissions().can('team.manage');
    const [quiz, setQuiz] = useState(() => (module?.quiz || []).map((item) => ({ ...item, key: Math.random(), answers: item.answers.join('\n') })));
    const change = (key, next) => setQuiz(quiz.map((item) => (item.key === key ? { ...item, ...next } : item)));
    const parts = (text) => (text || '').split(/^\s*---\s*$/m).map((part) => part.trim());
    const lines = (text) => text.split('\n').map((line) => line.trim()).filter(Boolean);

    return (
        <FormModal
            title={module ? 'Edit module' : 'Add module'}
            wide
            fields={[
                { name: 'title', label: 'Title', value: module?.title, required: true, half: true },
                { name: 'format', label: 'Format', type: 'select', value: module?.format || 'document', options: FORMATS, half: true },
                { name: 'score_category', label: 'Suggest to writers who score low in', type: 'select', value: module?.score_category, options: [{ value: '', label: 'Nobody in particular' }, ...AREAS], half: true },
                { name: 'video_url', label: 'Video link', type: 'url', icon: Link2, value: module?.video_url, half: true },
                { name: 'body', label: 'Text', type: 'textarea', rows: 8, value: module?.body },
                { name: 'slides', label: 'Slides', type: 'textarea', rows: 6, value: (module?.slides || []).join(SLIDE_BREAK), hint: 'Put --- on its own line between slides.' },
                { name: 'narration', label: 'Spoken text for each slide', type: 'textarea', rows: 6, value: (module?.narration || []).map((text) => text || '').join(SLIDE_BREAK), hint: 'The portal reads it aloud. Use the same --- lines as in the slides, or leave it empty.' },
                { name: 'is_published', label: verifies ? 'I have checked this. Publish it to the team' : 'Published to the team. An Admin checks new text first', type: 'checkbox', value: module?.is_published },
            ]}
            onClose={onClose}
            onSubmit={async (values) => {
                await saveModule(workspaceSlug, {
                    ...values,
                    slides: parts(values.slides).filter(Boolean),
                    narration: values.narration ? parts(values.narration) : [],
                    quiz: quiz.map((item) => ({ question: item.question, answers: lines(item.answers), correct: Number(item.correct) })),
                }, module?.id);
                onSaved();
            }}
        >
            <h3 className="card-title">Quiz</h3>
            {quiz.map((item, index) => (
                <fieldset className="quiz-question" key={item.key}>
                    <legend>Question {index + 1}</legend>
                    <Input label="Question" value={item.question} onChange={(event) => change(item.key, { question: event.target.value })} required />
                    <Textarea label="Answers, one per line" rows={3} value={item.answers} onChange={(event) => change(item.key, { answers: event.target.value })} />
                    <Select label="Right answer" value={item.correct} onChange={(event) => change(item.key, { correct: event.target.value })} options={lines(item.answers).map((answer, option) => ({ value: option, label: answer }))} />
                    <div><Button icon={Trash2} variant="danger" onClick={() => setQuiz(quiz.filter((other) => other.key !== item.key))}>Remove question</Button></div>
                </fieldset>
            ))}
            <div><Button icon={Plus} variant="secondary" onClick={() => setQuiz([...quiz, blank()])}>Add question</Button></div>
        </FormModal>
    );
}
