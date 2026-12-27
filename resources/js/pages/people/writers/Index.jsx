import React, { useState } from 'react';
import { AtSign, Clock3, Eye, MapPin, Pencil, Search, UserRound } from 'lucide-react';
import { getClientOptions } from '@/api/clientProfile';
import { findWriters, getWriter, getWriters, updateWriter } from '@/api/people';
import Checkbox from '@/components/forms/Checkbox';
import FormModal from '@/components/forms/FormModal';
import SearchInput from '@/components/forms/SearchInput';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import DetailList from '@/components/ui/DetailList';
import Drawer from '@/components/ui/Drawer';
import EmptyState from '@/components/ui/EmptyState';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useUrlTab } from '@/hooks/useUrlTab';
import { useWorkspace } from '@/hooks/useWorkspace';
import WriterFeedback from '@/pages/people/writers/WriterFeedback';
import WriterRanking from '@/pages/people/writers/WriterRanking';
import WriterReview from '@/pages/people/writers/WriterReview';
import { formatNumber } from '@/utils/formatNumber';
import { formatMoney } from '@/utils/money';

function WriterDrawer({ id, base, onClose }) {
    const { workspaceSlug } = useWorkspace();
    const resource = useResource(() => getWriter(workspaceSlug, id), [id]);

    return (
        <Drawer title={resource.data?.name || 'Writer'} subtitle={resource.data?.email} onClose={onClose}>
            <Resource resource={resource} label="Loading writer">
                {(writer) => (
                    <div className="page-stack">
                        <DetailList single items={[
                            { label: 'Team Leader', value: writer.team_leader || 'Not set' },
                            { label: 'Phone', value: writer.phone || 'Not set' },
                            { label: 'Location', value: writer.location || 'Not set' },
                            { label: 'Hours a week', value: writer.hours ?? 'Not set' },
                            { label: 'Slack', value: writer.slack || 'Not set' },
                            'word_rate' in writer && { label: 'Rate per word', value: formatMoney(writer.word_rate, 'AUD', 4) },
                            { label: 'Likes to write about', value: writer.niches.join(', ') || 'No ratings of 7 or more' },
                            { label: 'Likes to write', value: writer.types.join(', ') || 'No ratings of 7 or more' },
                            { label: 'Favourite drink', value: writer.favourite_drink || 'Not set' },
                        ]} />
                        <WriterReview writerId={writer.id} />
                        <WriterFeedback writer={writer} base={base} />
                    </div>
                )}
            </Resource>
        </Drawer>
    );
}

/** Looks for a writer by topic and type, before there is a piece. */
function FindWriter({ choices, onOpen, onClose }) {
    const { workspaceSlug } = useWorkspace();
    const [pick, setPick] = useState({ topic: '', type: '' });
    const resource = useResource(() => (pick.topic || pick.type ? findWriters(workspaceSlug, pick) : Promise.resolve({ data: [] })), [pick.topic, pick.type]);
    const options = (list, label) => [{ value: '', label }, ...list.map((item) => ({ value: item, label: item }))];

    return (
        <Modal title="Find the best writer" description="From their own ratings for the topic and type, and their recent scores." wide onClose={onClose}>
            <div className="form-stack">
                <div className="form-row">
                    <Select label="Topic" value={pick.topic} onChange={(event) => setPick({ ...pick, topic: event.target.value })} options={options(choices.topics, 'Any topic')} />
                    <Select label="Type" value={pick.type} onChange={(event) => setPick({ ...pick, type: event.target.value })} options={options(choices.types, 'Any type')} />
                </div>
                <Resource resource={resource} label="Comparing writers">
                    {(writers) => (writers.length ? (
                        <ol className="list">{writers.slice(0, 10).map((writer, index) => <li className="list-row" key={writer.id}><span><button className="client-link link-button" type="button" onClick={() => onOpen(writer.id)}>{index + 1}. {writer.name}</button><span className="cell-sub">{[writer.industry_rating && `Topic ${writer.industry_rating}/10`, writer.type_rating && `Type ${writer.type_rating}/10`, writer.score && `Average score ${writer.score}`, writer.hours && `${writer.hours} hours a week`].filter(Boolean).join(' · ') || 'No ratings or scores yet'}</span></span><span className="cell-nowrap">Fit {writer.fit}</span></li>)}</ol>
                    ) : <p className="muted">{pick.topic || pick.type ? 'No writers to compare yet.' : 'Choose a topic, a type or both.'}</p>)}
                </Resource>
            </div>
        </Modal>
    );
}

function EditWriter({ writer, steps, onClose, onSaved }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const options = useResource(() => getClientOptions(workspaceSlug));
    const [onboarding, setOnboarding] = useState(writer.onboarding_steps);

    if (!options.data) return null;

    return (
        <FormModal
            title={`Edit ${writer.name}`}
            wide
            fields={[
                { name: 'team_leader_id', label: 'Team Leader', type: 'select', value: writer.team_leader_id, options: [{ value: '', label: 'Not set' }, ...options.data.team_leaders], half: true },
                { name: 'hours_per_week', label: 'Hours a week', type: 'number', min: 0, max: 168, icon: Clock3, value: writer.hours, half: true },
                { name: 'location', label: 'Location', icon: MapPin, value: writer.location, half: true },
                { name: 'slack', label: 'Slack name', icon: AtSign, value: writer.slack, half: true },
                can('commercial.terms.update') && { name: 'word_rate', label: 'Rate per word (AUD). Used for new assignments only', type: 'number', min: 0, step: '0.0001', value: writer.word_rate },
            ]}
            onClose={onClose}
            onSubmit={async (values) => {
                await updateWriter(workspaceSlug, writer.id, { ...values, onboarding });
                onSaved();
            }}
        >
            <fieldset className="checkbox-group">
                <legend className="card-title">Onboarding</legend>
                {steps.map((step) => <Checkbox key={step} checked={Boolean(onboarding[step])} onChange={(event) => setOnboarding({ ...onboarding, [step]: event.target.checked })}>{step}</Checkbox>)}
            </fieldset>
        </FormModal>
    );
}

const TABS = ['Writers', 'Ranking'];

export default function Writers({ base }) {
    const { can } = usePermissions();
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { feedback, notify } = useAction();
    const resource = useResource(() => getWriters(workspaceSlug));
    const [search, setSearch] = useState('');
    const [tab, setTab] = useUrlTab(TABS);
    // A notification about a writer opens that writer.
    const [openId, setOpenId] = useState(() => Number(new URLSearchParams(window.location.search).get('writer')) || null);
    const [editing, setEditing] = useState(null);
    const [finding, setFinding] = useState(false);
    const editable = can('people.writers.update');
    const matches = (writer) => [writer.name, writer.email, writer.location, ...writer.niches, ...writer.types].join(' ').toLowerCase().includes(search.trim().toLowerCase());

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={workspaceName} title="Writers" description="Output, scores and what each writer likes to write. Figures cover the last 90 days." count={resource.data?.length} action={<Button icon={Search} disabled={!resource.data} onClick={() => setFinding(true)}>Find the best writer</Button>} />
            <Card>
                <Tabs tabs={TABS} activeTab={tab} onChange={setTab} label="Writer sections" />
                <TabPanel tab={tab}><div className="card-pad">{tab === 'Ranking' ? <WriterRanking /> : <Resource resource={resource} label="Loading writers">
                    {(writers) => {
                        const rows = writers.filter(matches);

                        return (
                            <div className="form-stack">
                                <SearchInput value={search} onChange={setSearch} placeholder="Search name, topic or type" />
                                {rows.length ? (
                                    <Table wide rows={rows} rowKey={(writer) => writer.id} columns={[
                                        { key: 'name', label: 'Writer', render: (writer) => <><button className="client-link link-button" type="button" onClick={() => setOpenId(writer.id)}>{writer.name}</button><span className="cell-sub">{writer.niches.join(', ') || 'No topic ratings yet'}</span>{writer.next ? <span className="cell-sub"><strong>Next step:</strong> {writer.next}</span> : null}</> },
                                        { key: 'contact', label: 'Contact', cellClassName: 'cell-break', render: (writer) => <>{writer.email}<span className="cell-sub">{[writer.phone, writer.slack, writer.location].filter(Boolean).join(' · ')}</span></> },
                                        { key: 'team_leader', label: 'Team Leader and hours', render: (writer) => <>{writer.team_leader || <span className="table-muted">Not set</span>}<span className="cell-sub">{writer.hours == null ? 'Hours not set' : `${writer.hours} hours a week`}</span></> },
                                        { key: 'pieces', label: 'Output', render: (writer) => <>{writer.pieces} pieces<span className="cell-sub">{formatNumber(writer.words)} words</span></> },
                                        { key: 'score', label: 'Score', render: (writer) => (writer.score === null ? <span className="table-muted">No scores</span> : <>{writer.score}<span className="cell-sub">{writer.tier}</span></>) },
                                        { key: 'on_time', label: 'On time', render: (writer) => (writer.on_time === null ? '—' : `${writer.on_time}%`) },
                                        { key: 'onboarding_done', label: 'Onboarding', render: (writer) => <Badge status={writer.onboarding_done === writer.onboarding_total ? 'done' : 'pending'}>{writer.onboarding_done} of {writer.onboarding_total}</Badge> },
                                        { key: 'actions', label: 'Actions', render: (writer) => <RowActions label={`Open actions for ${writer.name}`} actions={[{ label: 'View', icon: Eye, onClick: () => setOpenId(writer.id) }, editable ? { label: 'Edit', icon: Pencil, onClick: () => setEditing(writer) } : null]} /> },
                                    ]} />
                                ) : <EmptyState icon={UserRound} title="No writers found" copy={writers.length ? 'Change the search.' : 'Add a team member with the Writer role first.'} />}
                            </div>
                        );
                    }}
                </Resource>}</div></TabPanel>
            </Card>
            {finding ? <FindWriter choices={resource.response.choices} onOpen={(id) => { setFinding(false); setOpenId(id); }} onClose={() => setFinding(false)} /> : null}
            {openId ? <WriterDrawer id={openId} base={base} onClose={() => setOpenId(null)} /> : null}
            {editing ? <EditWriter writer={editing} steps={editing.onboarding_labels} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); notify('Writer updated.'); resource.reload(); }} /> : null}
        </div>
    );
}
