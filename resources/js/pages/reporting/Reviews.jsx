import React, { useState } from 'react';
import { CalendarDays, Gauge, History, MessageSquareQuote, Percent, Send, ShieldAlert, Star } from 'lucide-react';
import { addReview, getSurveys, requestReview, saveWeights, sendSurvey } from '@/api/reporting';
import FormModal from '@/components/forms/FormModal';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import StatsGrid from '@/components/ui/StatsGrid';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import MoreTable from '@/components/ui/MoreTable';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { NEEDS_ATTENTION } from '@/utils/statTones';

const SURVEY = { approval: ['pending', 'Waits for the Team Leader'], waiting: ['pending', 'Waiting for an answer'], done: ['done', 'Answered'], never: ['default', 'Never sent'] };

const SORTS = { name: 'Name', nps: 'Last answer', stars: 'Stars', satisfaction: 'Satisfaction' };
const read = { nps: (client) => client.nps, stars: (client) => client.stars, satisfaction: (client) => client.satisfaction?.score ?? null };
/** The lowest first, so clients who need attention are on top. Clients without a figure come last. */
const ranked = (clients, by) => (by === 'name' ? clients : [...clients].sort((a, b) => (read[by](a) ?? Infinity) - (read[by](b) ?? Infinity) || 0));

function totals(clients) {
    const answers = clients.filter((client) => client.nps !== null);
    const risky = answers.filter((client) => client.nps <= 6).length;
    const count = clients.reduce((sum, client) => sum + client.reviews_count, 0);

    return [
        { label: 'Average answer', value: answers.length ? (answers.reduce((sum, client) => sum + client.nps, 0) / answers.length).toFixed(1) : '—', trend: `${answers.length} clients answered`, icon: Gauge, variant: 'blue' },
        { label: 'At risk', value: risky, trend: 'Answered 6 or lower', icon: ShieldAlert, ...(risky ? NEEDS_ATTENTION : { variant: 'success' }) },
        { label: 'Surveys due', value: clients.filter((client) => client.survey_due).length, trend: 'Asked by itself, after release', icon: Send, variant: 'violet' },
        { label: 'Reviews', value: count, trend: count ? `${(clients.reduce((sum, client) => sum + (client.stars || 0) * client.reviews_count, 0) / count).toFixed(1)} of 5 on average` : 'None yet', icon: Star, variant: 'orange' },
    ];
}

export default function Reviews() {
    const { can } = usePermissions();
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { feedback, notify, run } = useAction();
    const resource = useResource(() => getSurveys(workspaceSlug));
    const [modal, setModal] = useState(null);
    const [sort, setSort] = useState('name');
    const sends = can('reporting.surveys.send');
    const weights = resource.response?.weights;
    const labels = resource.response?.labels || {};

    async function act(action, message) {
        if (await run(action, message)) resource.reload();
    }

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={workspaceName} title="Surveys and reviews" description="Each client is asked at most once every six months, and every client is asked the same way." action={weights ? <Button icon={Percent} variant="secondary" onClick={() => setModal({ type: 'weights' })}>Score weights</Button> : null} />
            <Card padded>
                <Resource resource={resource} label="Loading surveys">
                    {(clients) => (clients.length ? (
                        <div className="form-stack">
                        <StatsGrid stats={totals(clients)} />
                        <div className="filter-bar"><Select label="Sort by" value={sort} onChange={(event) => setSort(event.target.value)} options={Object.entries(SORTS).filter(([value]) => value !== 'satisfaction' || clients.some((client) => client.satisfaction)).map(([value, label]) => ({ value, label }))} /></div>
                        <MoreTable wide rows={ranked(clients, sort)} rowKey={(client) => client.id} columns={[
                            { key: 'name', label: 'Client', render: (client) => <><strong>{client.name}</strong>{client.comment ? <span className="cell-sub">“{client.comment}”</span> : null}</> },
                            { key: 'satisfaction', label: 'Satisfaction', render: (client) => (client.satisfaction ? <button type="button" className="client-link link-button" onClick={() => setModal({ type: 'score', client })}>{client.satisfaction.score ?? 'No data'}</button> : '—') },
                            { key: 'nps', label: 'Last answer', render: (client) => (client.nps === null ? '—' : <>{client.nps} of 10{client.previous.length ? <span className="cell-sub">Before: {client.previous.join(', ')}</span> : null}</>) },
                            { key: 'survey_status', label: 'Survey', render: (client) => <><Badge status={SURVEY[client.survey_status][0]}>{SURVEY[client.survey_status][1]}</Badge>{client.survey_due ? <span className="cell-sub">Due</span> : null}</> },
                            { key: 'review', label: 'Review', cellClassName: 'cell-nowrap', render: (client) => (client.review ? <>{client.stars} of 5<span className="cell-sub">{client.reviews_count} {client.reviews_count === 1 ? 'review' : 'reviews'}, last {formatDate(client.review.reviewed_on)}</span></> : '—') },
                            { key: 'actions', label: 'Actions', render: (client) => <RowActions label={`Open actions for ${client.name}`} actions={[
                                client.rounds.length || client.reviews.length ? { label: 'View answers and reviews', icon: History, onClick: () => setModal({ type: 'history', client }) } : null,
                                ...(sends ? [
                                client.survey_due ? { label: 'Send survey', icon: Send, confirm: { title: `Send a survey to ${client.name}?`, description: 'It opens in their portal once their Team Leader releases it. The email about it waits in the outbox for approval.', confirmLabel: 'Send survey' }, onClick: () => act(() => sendSurvey(workspaceSlug, client.id), (response) => (response.data.status === 'released' ? 'Survey sent to the portal.' : 'The Team Leader of this client was asked to release it.')) } : null,
                                { label: 'Ask for a review', icon: MessageSquareQuote, confirm: { title: `Ask ${client.name} for a review?`, description: 'The email waits in the outbox for approval.', confirmLabel: 'Write the email' }, onClick: () => act(() => requestReview(workspaceSlug, client.id), 'The request is in the outbox.') },
                                { label: 'Record a review', icon: Star, onClick: () => setModal({ type: 'review', client }) },
                            ] : []),
                            ]} /> },
                        ]} />
                        </div>
                    ) : <EmptyState icon={Star} title="No clients" copy="Clients you can access appear here." />)}
                </Resource>
            </Card>
            {modal?.type === 'review' ? <FormModal title={`Record a review from ${modal.client.name}`} fields={[{ name: 'stars', label: 'Stars', type: 'select', value: 5, options: [5, 4, 3, 2, 1].map((value) => ({ value, label: `${value} of 5` })), half: true }, { name: 'reviewed_on', label: 'Date', type: 'date', icon: CalendarDays, value: new Date().toLocaleDateString('en-CA'), required: true, half: true }, { name: 'text', label: 'What they wrote', type: 'textarea' }]} onClose={() => setModal(null)} onSubmit={async (values) => { await addReview(workspaceSlug, modal.client.id, values); setModal(null); notify('Review recorded.'); resource.reload(); }} /> : null}
            {modal?.type === 'weights' ? <FormModal title="Score weights" description="How much each input counts. They must add up to 100. An input without data is left out." fields={Object.entries(labels).map(([name, label]) => ({ name, label, type: 'number', min: 0, max: 100, icon: Percent, value: weights[name], required: true }))} onClose={() => setModal(null)} onSubmit={async (values) => { await saveWeights(workspaceSlug, Object.fromEntries(Object.entries(values).map(([key, value]) => [key, Number(value)]))); setModal(null); notify('Weights saved.'); resource.reload(); }} /> : null}
            {modal?.type === 'history' ? <HistoryModal client={modal.client} onClose={() => setModal(null)} /> : null}
            {modal?.type === 'score' ? <SatisfactionModal client={modal.client} onClose={() => setModal(null)} /> : null}
        </div>
    );
}

function HistoryModal({ client, onClose }) {
    const { formatDate } = useDateFormatter();

    return (
        <Modal title={client.name} description="Survey answers and reviews, newest first." onClose={onClose}>
            <h3 className="card-title">Survey answers</h3>
            {client.rounds.length ? <ul className="list">{client.rounds.map((round) => <li className="list-row" key={round.at}><span><strong>{round.nps === null ? 'No score' : `${round.nps} of 10`}</strong>{round.comment ? <span className="cell-sub">{round.comment}</span> : null}</span><span className="muted">{formatDate(round.at)}</span></li>)}</ul> : <p className="muted">No answers yet.</p>}
            <h3 className="card-title">Reviews</h3>
            {client.reviews.length ? <ul className="list">{client.reviews.map((review, index) => <li className="list-row" key={index}><span><strong>{review.stars} of 5</strong>{review.text ? <span className="cell-sub">{review.text}</span> : null}</span><span className="muted">{formatDate(review.reviewed_on)}</span></li>)}</ul> : <p className="muted">No reviews yet.</p>}
        </Modal>
    );
}

function SatisfactionModal({ client, onClose }) {
    const { satisfaction } = client;

    return (
        <Modal title={`Satisfaction: ${satisfaction.score ?? 'no data'}`} description={client.name} onClose={onClose}>
            <ul className="list">
                {satisfaction.inputs.map((input) => <li className="list-row" key={input.key}><span><strong>{input.label}</strong><span className="cell-sub">Weight {input.weight}</span></span><span>{input.value === null ? 'No data' : input.value}</span></li>)}
            </ul>
        </Modal>
    );
}
