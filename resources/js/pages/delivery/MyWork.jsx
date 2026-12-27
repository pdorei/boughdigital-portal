import React from 'react';
import { PenLine } from 'lucide-react';
import { getAssignments } from '@/api/delivery';
import { getOwnProfile } from '@/api/people';
import { ResultsLine } from '@/components/delivery/PieceResults';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import Table from '@/components/ui/Table';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useUrlTab } from '@/hooks/useUrlTab';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import WriterFeedback from '@/pages/people/writers/WriterFeedback';
import WriterPreferences from '@/pages/people/writers/WriterPreferences';
import { LatestNotifications, WriterNumbers } from '@/pages/people/writers/WriterSummary';
import { formatNumber } from '@/utils/formatNumber';

const TABS = ['Assignments', 'Feedback', 'Preferences', 'Onboarding'];

function Assignments({ base }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const resource = useResource(() => getAssignments(workspaceSlug));
    useLive(['delivery', 'me'], resource.reload);

    return (
        <Resource resource={resource} label="Loading assignments">
            {(pieces) => (
                <div className="page-stack">
                    <WriterNumbers pieces={pieces} />
                    {pieces.length ? (
                        <Table rows={pieces} rowKey={(piece) => piece.id} columns={[
                            { key: 'title', label: 'Piece', render: (piece) => <><a className="client-link" href={`${base}/editor/${piece.id}`}>{piece.title}</a><span className="cell-sub">{piece.client}{piece.type ? ` · ${piece.type}` : ''}</span></> },
                            { key: 'due', label: 'Due', cellClassName: 'cell-nowrap', render: (piece) => formatDate(piece.due) },
                            { key: 'words', label: 'Words', render: (piece) => `${formatNumber(piece.words || 0)}${piece.target ? ` of ${formatNumber(piece.target)}` : ''}` },
                            { key: 'stage', label: 'Stage', render: (piece) => <><Badge status={piece.stage}>{piece.stage_label}</Badge><span className="cell-sub">{piece.editable ? 'You can edit' : 'Read only'}</span></> },
                            { key: 'results', label: 'Results', render: (piece) => <ResultsLine results={piece.results} /> },
                        ]} />
                    ) : <EmptyState icon={PenLine} title="No assignments yet" copy="Pieces appear here when a Team Leader assigns them to you." />}
                    <LatestNotifications />
                </div>
            )}
        </Resource>
    );
}

function OwnProfile({ tab, base }) {
    const { workspaceSlug } = useWorkspace();
    const resource = useResource(() => getOwnProfile(workspaceSlug));

    return (
        <Resource resource={resource} label="Loading your profile">
            {(profile) => (
                <>
                    {tab === 'Feedback' ? <WriterFeedback writer={profile} base={base} /> : null}
                    {tab === 'Preferences' ? <WriterPreferences profile={profile} onSaved={resource.setData} /> : null}
                    {tab === 'Onboarding' ? (
                        <ul className="list">
                            {profile.onboarding.map((step) => <li className="list-row" key={step.label}><strong>{step.label}</strong><Badge status={step.done ? 'done' : 'pending'}>{step.done ? 'Done' : 'To do'}</Badge></li>)}
                        </ul>
                    ) : null}
                </>
            )}
        </Resource>
    );
}

export default function MyWork({ base }) {
    const { workspaceName } = useWorkspace();
    const [tab, setTab] = useUrlTab(TABS);

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="My work" description="Your assignments, feedback and writing preferences." />
            <Card>
                <Tabs tabs={TABS} activeTab={tab} onChange={setTab} label="My work sections" />
                <TabPanel tab={tab}><div className="card-pad">{tab === 'Assignments' ? <Assignments base={base} /> : <OwnProfile tab={tab} base={base} />}</div></TabPanel>
            </Card>
        </div>
    );
}
