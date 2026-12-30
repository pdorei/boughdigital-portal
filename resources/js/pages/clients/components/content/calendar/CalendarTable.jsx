import React from 'react';
import { CalendarDays, Eye, FilePlus2, Pencil, PenLine, Send, Trash2, UserCheck, UserPlus } from 'lucide-react';
import GenerateButton from '@/components/delivery/GenerateButton';
import Badge from '@/components/ui/Badge';
import EmptyState from '@/components/ui/EmptyState';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';
import { optionLabel } from '@/utils/options';
import PillarName from '@/pages/clients/components/content/PillarName';

export function calendarActions(entry, { articleUrl, onView, onEdit, onDelete, onCreateArticle, canCreateArticle, onStart = null, editorUrl = null, onAssign = null, onRelease = null }) {
    return [
        { label: 'View', icon: Eye, onClick: () => onView(entry) },
        entry.can?.update ? { label: 'Edit', icon: Pencil, onClick: () => onEdit(entry) } : null,
        entry.article?.stage_key && editorUrl ? { label: 'Open in the editor', icon: PenLine, href: editorUrl(entry.article.id) } : null,
        onAssign && !['approved', 'delivered', 'published'].includes(entry.article?.stage_key) ? { label: entry.writer ? 'Change writer' : 'Assign', icon: UserPlus, onClick: () => onAssign(entry) } : null,
        entry.article ? { label: 'Open article', icon: FilePlus2, href: articleUrl(entry.article.id) } : null,
        onRelease && entry.awaits_release && entry.can?.update ? { label: 'Show to the client', icon: UserCheck, onClick: () => onRelease(entry) } : null,
        !entry.article && onStart ? { label: 'Start delivery', icon: Send, onClick: () => onStart(entry) } : null,
        !entry.article && canCreateArticle ? { label: 'Create article', icon: FilePlus2, onClick: () => onCreateArticle(entry) } : null,
        entry.can?.delete ? {
            label: 'Delete',
            icon: Trash2,
            variant: 'danger',
            confirm: {
                title: `Delete "${entry.title}"?`,
                description: entry.article ? 'The calendar entry is removed. Its linked article is kept.' : 'The calendar entry is removed permanently.',
                confirmLabel: 'Delete entry',
            },
            onClick: () => onDelete(entry),
        } : null,
    ];
}

const BEFORE_CHECKING = ['not_started', 'brief_ready', 'writing', 'revisions'];

/** The brief or draft of a line: a link when it exists, otherwise one click has Claude write it. */
function WorkCell({ entry, kind, base, generate, writing }) {
    const piece = entry.article;
    const url = piece?.[`${kind}_doc_url`];
    const ready = piece?.[`has_${kind}`];
    const running = writing(entry, kind);
    // A draft follows the brief; text somebody wrote is only replaced from the editor.
    const possible = generate && !ready && (kind === 'brief' ? !piece?.stage_key || piece.stage_key === 'not_started' : piece?.has_brief && piece.stage_key !== 'not_started' && BEFORE_CHECKING.includes(piece.stage_key));
    if (running || possible) return <GenerateButton kind={kind} exists={false} running={running} busy={false} onGenerate={(replace) => generate(entry, kind, replace)} />;
    if (url) return <a className="link" href={url} target="_blank" rel="noopener noreferrer">{kind === 'brief' ? 'Brief' : 'Draft'}</a>;

    return ready ? <a className="link" href={`${base}/editor/${piece.id}`}>Open</a> : <span className="table-muted">—</span>;
}

function Results({ results, url }) {
    if (!results) return <span className="table-muted">—</span>;
    const position = results.position ? `Position ${results.position}` : results.measured ? 'Not in top 100' : 'Not measured';

    return <>{url ? <a className="link" href={url} target="_blank" rel="noopener noreferrer">{position}</a> : position}{results.volume === null ? null : <span className="cell-sub">{formatNumber(results.volume)} searches a month</span>}{results.clicks === null ? null : <span className="cell-sub">{formatNumber(results.clicks)} clicks{results.enquiries === null ? '' : `, ${formatNumber(results.enquiries)} enquiries`}</span>}</>;
}

export default function CalendarTable({ entries, actions, onView, base, generate, writing }) {
    const { formatDate } = useDateFormatter();
    const { options } = useWorkspace();

    if (!entries.length) {
        return <EmptyState icon={CalendarDays} title="Nothing planned" copy="Add the articles and pages this client should publish, with keywords, writers and dates." />;
    }

    return (
        <Table
            wide
            columns={[
                {
                    key: 'title',
                    label: 'Title',
                    render: (entry) => (
                        <>
                            <button type="button" className="client-link link-button" onClick={() => onView(entry)}>{entry.title}</button>
                            <span className="cell-sub">{[optionLabel(options.content_types, entry.content_type), entry.target_keyword, entry.topic].filter(Boolean).join(' · ')}</span>
                        </>
                    ),
                },
                { key: 'due_date', label: 'Due', cellClassName: 'cell-nowrap', render: (entry) => <>{formatDate(entry.due_date, 'No due date')}{entry.publish_date ? <span className="cell-sub">Publish {formatDate(entry.publish_date)}</span> : null}</> },
                { key: 'pillar', label: 'Pillar', render: (entry) => <PillarName pillar={entry.pillar} /> },
                { key: 'writer', label: 'Writer', render: (entry) => entry.writer?.name || <span className="table-muted">Unassigned</span> },
                { key: 'status', label: 'Status', render: (entry) => <><Badge status={entry.status}>{optionLabel(options.content_calendar_statuses, entry.status)}</Badge>{entry.article?.stage ? <span className="cell-sub">{entry.article.stage}</span> : null}{entry.awaits_release ? <span className="cell-sub">Client cannot see it yet</span> : null}</> },
                { key: 'brief', label: 'Brief', render: (entry) => <WorkCell entry={entry} kind="brief" base={base} generate={generate} writing={writing} /> },
                { key: 'draft', label: 'Draft', render: (entry) => <WorkCell entry={entry} kind="draft" base={base} generate={generate} writing={writing} /> },
                { key: 'results', label: 'Results', render: (entry) => <Results results={entry.results} url={entry.article?.published_url} /> },
                { key: 'actions', label: 'Actions', render: (entry) => <RowActions label={`Open actions for ${entry.title}`} actions={actions(entry)} /> },
            ]}
            rows={entries}
            rowKey={(entry) => entry.id}
        />
    );
}
