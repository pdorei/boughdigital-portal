import React, { useEffect, useState } from 'react';
import { MessageSquarePlus, Sparkles, Star } from 'lucide-react';
import { checkPiece, commentOnPiece, requestAiScore, scorePiece } from '@/api/delivery';
import Checkbox from '@/components/forms/Checkbox';
import FormModal from '@/components/forms/FormModal';
import BarList from '@/components/charts/BarList';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import { useDateFormatter } from '@/hooks/useDateFormatter';

const MAX = 20;
const LOOK_MS = 4000;
const GIVE_UP_MS = 330000;

/** Why the AI check gave its points, and the changes it proposes. Only the people who run the work get these. */
function ScoreDetails({ score, categories, busy, act, workspaceSlug, pieceId }) {
    const { justifications = {}, key_issues: issues, updates = [], workload } = score.details || {};

    return (
        <>
            {score.action ? <p className="text-sm"><strong>Recommended:</strong> {score.action}</p> : null}
            {Object.keys(justifications).length ? (
                <details className="notice">
                    <summary>Reasons for each score</summary>
                    <ul className="list">{categories.filter((category) => justifications[category.value]).map((category) => <li className="list-row" key={category.value}><span><strong>{category.label}</strong><span className="cell-sub preserve-lines">{justifications[category.value]}</span></span></li>)}</ul>
                </details>
            ) : null}
            {issues ? <details className="notice"><summary>Key issues</summary><p className="preserve-lines">{issues}</p></details> : null}
            {updates.length ? (
                <details className="notice">
                    <summary>Recommended changes ({updates.length})</summary>
                    <ul className="list">{updates.map((update) => <li className="list-row" key={update}><span className="preserve-lines">{update}</span><Button icon={MessageSquarePlus} variant="ghost" disabled={busy} onClick={() => act(() => commentOnPiece(workspaceSlug, pieceId, { body: update, anchor: null }), 'Added to the comments.')}>Add as comment</Button></li>)}</ul>
                </details>
            ) : null}
            {workload ? <p className="muted text-sm preserve-lines">{workload}</p> : null}
            {score.prompt ? <p className="muted text-sm">Scored with {score.prompt}.</p> : null}
        </>
    );
}

/** What the Team Leader looks at before this version goes out. New text clears the ticks. */
function Checklist({ review, busy, act, workspaceSlug, pieceId }) {
    if (review.missing) return <p className="notice">The points of this check are not in the portal yet. An Admin of Bough Digital adds them under Content types. Until then nothing is blocked.</p>;
    if (!review.points.length) return null;
    const toggle = (point) => act(() => checkPiece(workspaceSlug, pieceId, review.ticked.includes(point) ? review.ticked.filter((other) => other !== point) : [...review.ticked, point]), 'Checklist saved.');

    return (
        <section className="form-stack">
            <div className="between-row"><h3 className="card-title">Review checklist</h3><Badge status={review.ticked.length === review.points.length ? 'done' : 'default'}>{review.ticked.length} of {review.points.length}</Badge></div>
            {review.points.map((point) => <Checkbox key={point} name="point" value={point} disabled={busy || !review.can_tick} checked={review.ticked.includes(point)} onChange={() => toggle(point)}>{point}</Checkbox>)}
            {review.can_tick ? null : <p className="muted text-sm">Only the client's Team Leader ticks these, while the piece is with them.</p>}
        </section>
    );
}

export default function ScorePanel({ piece, busy, act, workspaceSlug, reload, notify }) {
    const { formatDateTime } = useDateFormatter();
    const [scoring, setScoring] = useState(false);
    // The newest AI score at the moment a new one was asked for.
    const [waiting, setWaiting] = useState(null);
    const ai = piece.scores.filter((score) => score.type === 'ai');
    const latest = ai.find((score) => score.current);

    useEffect(() => {
        if (!waiting) return undefined;
        if ((ai[0]?.id || 0) !== waiting.id) {
            setWaiting(null);
            notify('The new AI score is ready.');

            return undefined;
        }
        const timer = window.setTimeout(() => {
            if (Date.now() - waiting.since > GIVE_UP_MS) {
                setWaiting(null);
                notify('No new score arrived. Check that Claude is connected, then try again.', 'warning');
            } else {
                reload().then(() => setWaiting((current) => current && { ...current }));
            }
        }, LOOK_MS);

        return () => window.clearTimeout(timer);
    }, [waiting, piece.scores]);

    return (
        <div className="form-stack">
            <div className="inline-actions">
                {piece.can.score ? <Button icon={Star} onClick={() => setScoring(true)}>Score this version</Button> : null}
                {piece.can.ai_score && piece.ai_available ? <Button icon={Sparkles} variant="secondary" disabled={busy || Boolean(waiting)} aria-live="polite" onClick={async () => { if (await act(() => requestAiScore(workspaceSlug, piece.id), 'Claude is scoring this version.')) setWaiting({ id: ai[0]?.id || 0, since: Date.now() }); }}>{waiting ? 'Scoring…' : 'Run AI quality score'}</Button> : null}
            </div>
            <Checklist review={piece.review} busy={busy} act={act} workspaceSlug={workspaceSlug} pieceId={piece.id} />
            {piece.scores.map((score) => (
                <section className="score-block" key={score.id}>
                    <div className="between-row"><strong>{score.type === 'ai' ? 'AI check' : 'Team Leader'}: {score.total} of 100</strong><Badge status={score.current ? 'done' : 'default'}>{score.current ? 'This version' : 'Older version'}</Badge></div>
                    <p className="muted text-sm">{score.tier} · {formatDateTime(score.at)}</p>
                    <BarList max={MAX} rows={piece.score_categories.map((category) => ({ label: category.label, value: score.categories?.[category.value] ?? null }))} />
                    {score.notes ? <p className="preserve-lines text-sm">{score.notes}</p> : null}
                    {score.details || score.prompt ? <ScoreDetails score={score} categories={piece.score_categories} busy={busy} act={act} workspaceSlug={workspaceSlug} pieceId={piece.id} /> : null}
                </section>
            ))}
            {!piece.scores.length ? <p className="muted">No scores yet. This version needs a Team Leader score before it can go to the client.</p> : null}
            {scoring ? (
                <FormModal
                    title="Score this version"
                    description={latest ? `Filled in from the AI check. Your score is the one that counts, so change what you see differently. 0 to ${MAX} points in each area.` : `Give 0 to ${MAX} points in each area.`}
                    wide
                    fields={[
                        ...piece.score_categories.map((category) => ({ name: category.value, label: category.label, type: 'number', icon: Star, min: 0, max: MAX, required: true, half: true, value: latest?.categories?.[category.value] })),
                        { name: 'notes', label: 'Feedback for the writer', type: 'textarea', rows: 8, value: latest?.notes },
                    ]}
                    submitLabel="Save score"
                    onClose={() => setScoring(false)}
                    onSubmit={async ({ notes, ...points }) => {
                        let failure = null;
                        await act(() => scorePiece(workspaceSlug, piece.id, { categories: Object.fromEntries(Object.entries(points).map(([key, value]) => [key, Number(value)])), notes }).catch((error) => { failure = error; throw error; }), 'Score saved.');
                        if (failure) throw failure;
                        setScoring(false);
                    }}
                />
            ) : null}
        </div>
    );
}
