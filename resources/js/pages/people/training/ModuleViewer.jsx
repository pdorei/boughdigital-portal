import React, { useEffect, useState } from 'react';
import { ExternalLink } from 'lucide-react';
import { submitModule, trackModule } from '@/api/people';
import Button from '@/components/ui/Button';
import Drawer from '@/components/ui/Drawer';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useWorkspace } from '@/hooks/useWorkspace';
import Slides from '@/pages/people/training/Slides';
import { videoPlayer } from '@/utils/video';

export default function ModuleViewer({ module, onClose }) {
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, run } = useAction();
    const player = module.video_url ? videoPlayer(module.video_url) : null;
    // Progress is a help, not a gate: when it cannot be saved the module still works.
    const seen = (slides) => module.is_published && trackModule(workspaceSlug, module.id, slides).catch(() => {});

    useEffect(() => { if (!module.slides.length) seen(1); }, []);
    const [answers, setAnswers] = useState({});
    const [result, setResult] = useState(null);
    const quiz = module.quiz;

    async function submit(event) {
        event.preventDefault();
        const response = await run(() => submitModule(workspaceSlug, module.id, quiz.length ? quiz.map((_, index) => answers[index]) : null));
        if (response) setResult(response.data);
    }

    return (
        <Drawer title={module.title} subtitle={module.result?.completed_at ? 'You have completed this module' : null} busy={busy} onClose={onClose}>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="page-stack">
                {player?.type === 'frame' ? <iframe className="training-video" src={player.src} title={`Video: ${module.title}`} allow="fullscreen; picture-in-picture" allowFullScreen sandbox="allow-scripts allow-same-origin allow-presentation" referrerPolicy="strict-origin-when-cross-origin" loading="lazy" /> : null}
                {player?.type === 'file' ? <video className="training-video" src={player.src} controls preload="metadata" /> : null}
                {module.video_url && !player ? <div><Button icon={ExternalLink} variant="secondary" href={module.video_url} target="_blank" rel="noopener noreferrer">Watch the video</Button></div> : null}
                {module.slides.length ? <Slides slides={module.slides} narration={module.narration} onSeen={seen} /> : null}
                {module.body ? <p className="preserve-lines">{module.body}</p> : null}
                <form className="form-stack" onSubmit={submit}>
                    {quiz.map((question, index) => (
                        <fieldset className={`quiz-question${result?.wrong.includes(index) ? ' is-wrong' : ''}`} key={question.question}>
                            <legend>{index + 1}. {question.question}</legend>
                            {question.answers.map((answer, option) => (
                                <label className="checkbox-row" key={answer}><input type="radio" name={`question-${index}`} checked={answers[index] === option} onChange={() => { setAnswers({ ...answers, [index]: option }); setResult(null); }} />{answer}</label>
                            ))}
                            {result?.wrong.includes(index) ? <span className="field-error">Not right. Try again.</span> : null}
                        </fieldset>
                    ))}
                    {result ? <p className={`notice ${result.passed ? 'notice-info' : 'notice-warning'}`} role="status">{result.score === null ? 'Marked as completed.' : result.passed ? `Passed with ${result.score}%.` : `${result.score}%. You need ${result.pass_mark}% to pass.`}</p> : null}
                    <div><Button type="submit" loading={busy} disabled={quiz.some((_, index) => answers[index] === undefined)}>{quiz.length ? 'Check my answers' : 'Mark as completed'}</Button></div>
                </form>
            </div>
        </Drawer>
    );
}
