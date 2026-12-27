import React, { useEffect, useState } from 'react';
import { CalendarDays, Hash, Sparkles, Type } from 'lucide-react';
import { acceptPlan, getProposedPlan, requestPlan } from '@/api/delivery';
import Checkbox from '@/components/forms/Checkbox';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import Textarea from '@/components/forms/Textarea';
import Button from '@/components/ui/Button';
import LoadingState from '@/components/ui/LoadingState';
import Modal from '@/components/ui/Modal';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { isRunning, useGeneration } from '@/hooks/useGeneration';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';

const MONTHS = [1, 2, 3].map((count) => ({ value: count, label: count === 1 ? 'Next month' : `The next ${count} months` }));

/** What Claude is asked for. */
function AskForm({ busy, onAsk, allowance }) {
    function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        onAsk({ months: Number(form.get('months')), pieces: form.get('pieces') ? Number(form.get('pieces')) : null, notes: form.get('notes') || null });
    }

    return (
        <form className="form-stack" onSubmit={submit}>
            <p className="muted">Claude picks from this client's own keywords, groups them into topics, and proposes a title, type and date for each piece. You can change everything before anything is saved.</p>
            <div className="form-row">
                <Select name="months" label="Plan for" options={MONTHS} defaultValue={1} />
                <Input icon={Hash} name="pieces" type="number" min={1} max={40} label={allowance ? 'Pieces a month (empty: enough for the agreed words)' : 'Pieces a month'} required={!allowance} />
            </div>
            <Textarea name="notes" label="What should it take into account? (optional)" rows={3} hint="For example a launch, a season, or topics to leave out." />
            <div className="inline-actions action-group-end"><Button type="submit" icon={Sparkles} loading={busy}>Propose a plan</Button></div>
        </form>
    );
}

/** One proposed piece, open to change. */
function PlanRow({ row, index, options, onChange }) {
    const set = (field) => (event) => onChange(index, { [field]: event.target.value || null });

    return (
        <li className={`plan-row form-stack${row.keep ? '' : ' is-out'}`}>
            <div className="between-row">
                <Checkbox checked={row.keep} onChange={(event) => onChange(index, { keep: event.target.checked })}><strong>{row.keyword}</strong></Checkbox>
                <span className="muted text-sm">{[row.volume ? `${formatNumber(row.volume)} searches a month` : null, row.difficulty ? `difficulty ${row.difficulty}` : null].filter(Boolean).join(' · ')}</span>
            </div>
            {row.keep ? (
                <>
                    <Input icon={Type} label="Title" value={row.title || ''} maxLength={255} required onChange={set('title')} />
                    <div className="form-row">
                        <Select label="Type" value={row.content_type} onChange={set('content_type')} options={options.content_types.filter((type) => type.is_active || type.value === row.content_type)} />
                        <Select label="Search intent" value={row.intent || ''} onChange={set('intent')} options={[{ value: '', label: 'Not specified' }, ...options.search_intents]} />
                    </div>
                    <div className="form-row">
                        <Input icon={Type} label="Topic" value={row.topic || ''} maxLength={120} onChange={set('topic')} />
                        <Input icon={Type} label={row.new_pillar ? 'Pillar (new)' : 'Pillar'} value={row.pillar || ''} maxLength={255} onChange={set('pillar')} />
                    </div>
                    <div className="form-row">
                        <Input icon={CalendarDays} type="date" label="Due" value={row.due || ''} onChange={set('due')} />
                        <Input icon={Type} label="Angle" value={row.angle || ''} maxLength={2000} onChange={set('angle')} />
                    </div>
                    <p className="muted text-sm">{[row.why, row.secondary_keywords.length ? `Also covers: ${row.secondary_keywords.join(', ')}` : null].filter(Boolean).join(' · ')}</p>
                </>
            ) : null}
        </li>
    );
}

/** Claude's content plan for the coming months. Nothing reaches the calendar before it is accepted. */
export default function AiPlanDialog({ client, onAccepted, onClose }) {
    const { options, workspaceSlug } = useWorkspace();
    const { busy, feedback, notify, run } = useAction();
    const [loading, setLoading] = useState(true);
    const [proposal, setProposal] = useState(null);
    const [rows, setRows] = useState([]);
    const [replace, setReplace] = useState(true);
    const generation = useGeneration(workspaceSlug, (answer) => (answer.status === 'done' ? show(answer) : notify(answer.message, 'error')));
    const waiting = generation.running.length > 0;
    const chosen = rows.filter((row) => row.keep);

    function show(answer) {
        setProposal(answer);
        setRows(answer.result.pieces.map((piece) => ({ ...piece, keep: true })));
    }

    useEffect(() => {
        getProposedPlan(workspaceSlug, client.id).then(({ data }) => {
            if (isRunning(data)) generation.follow(data);
            else if (data?.status === 'done' && data.result?.pieces) show(data);
        }).catch((error) => notify(error.message, 'error')).finally(() => setLoading(false));
    }, [client.id]);

    async function ask(data) {
        const response = await run(() => requestPlan(workspaceSlug, client.id, data));
        if (response) generation.follow(response.data);
    }

    async function accept() {
        const pieces = chosen.map(({ title, keyword, secondary_keywords, topic, pillar, intent, content_type, due, angle }) => ({ title, keyword, secondary_keywords, topic, pillar, intent, content_type, due, angle }));
        const response = await run(() => acceptPlan(workspaceSlug, client.id, { generation_id: proposal.id, replace, pieces }));
        if (response) onAccepted(`${response.data.added} pieces added to the calendar.${response.data.skipped ? ` ${response.data.skipped} were left out because their keyword is already planned.` : ''}`);
    }

    return (
        <Modal
            title="Plan with Claude"
            description={client.name}
            wide
            busy={busy}
            onClose={onClose}
            footer={proposal && !waiting ? (
                <>
                    <Button variant="secondary" onClick={() => { setProposal(null); setRows([]); }} disabled={busy}>Ask again</Button>
                    <Button loading={busy} disabled={!chosen.length || chosen.some((row) => !row.title)} onClick={accept}>Accept {chosen.length} {chosen.length === 1 ? 'piece' : 'pieces'}</Button>
                </>
            ) : null}
        >
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {loading || waiting ? <LoadingState label={waiting ? 'Claude is working on the plan. You can close this and come back.' : 'Loading the last plan'} /> : proposal ? (
                <div className="form-stack">
                    {proposal.result.summary ? <p className="notice preserve-lines">{proposal.result.summary}</p> : null}
                    <ul className="form-stack">{rows.map((row, index) => <PlanRow key={row.keyword} row={row} index={index} options={options} onChange={(at, change) => setRows((current) => current.map((item, position) => (position === at ? { ...item, ...change } : item)))} />)}</ul>
                    <Checkbox checked={replace} onChange={(event) => setReplace(event.target.checked)}>Replace earlier proposals in these months that nobody changed</Checkbox>
                </div>
            ) : <AskForm busy={busy} onAsk={ask} allowance={client.monthly_word_allowance} />}
        </Modal>
    );
}
