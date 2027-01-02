import { usePermissions } from '@/hooks/usePermissions';
import React, { useEffect, useState } from 'react';
import { CalendarRange, Download, List, Plus } from 'lucide-react';
import FilterBar from '@/components/forms/FilterBar';
import Input from '@/components/forms/Input';
import SearchInput from '@/components/forms/SearchInput';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import Toast from '@/components/ui/Toast';
import { deleteCalendarEntry, getCalendarEntries, getPillars, releaseCalendarEntry, updateCalendarEntry } from '@/api/content';
import { generateEntryBrief, generateForPiece, startCalendarEntry } from '@/api/delivery';
import AssignWriterModal from '@/components/delivery/AssignWriterModal';
import FormModal from '@/components/forms/FormModal';
import { useGeneration } from '@/hooks/useGeneration';
import { useLive } from '@/hooks/useLive';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { useWorkspace } from '@/hooks/useWorkspace';
import CalendarAgenda from '@/pages/clients/components/content/calendar/CalendarAgenda';
import CalendarDetailsModal from '@/pages/clients/components/content/calendar/CalendarDetailsModal';
import CalendarExportModal from '@/pages/clients/components/content/calendar/CalendarExportModal';
import CalendarFormModal from '@/pages/clients/components/content/calendar/CalendarFormModal';
import PlanFromKeywords from '@/pages/clients/components/content/calendar/PlanFromKeywords';
import CalendarTable, { calendarActions } from '@/pages/clients/components/content/calendar/CalendarTable';

/**
 * "What content are we planning to produce?" — the client's editorial plan,
 * as a table or grouped by publish month.
 */
export default function CalendarManager({ client, base, writers, canCreateArticle }) {
    const { can: allowed } = usePermissions();
    const { options, workspaceSlug } = useWorkspace();
    const [view, setView] = useState('list');
    const [pillars, setPillars] = useState([]);
    const [modal, setModal] = useState(null);
    const [feedback, setFeedback] = useState({ message: null, tone: 'success' });
    const list = usePaginatedList((params) => getCalendarEntries(workspaceSlug, client.id, params), {
        initialFilters: { search: '', status: '', writer: '', pillar: '', type: '', from: '', to: '' },
        perPage: 50,
    });
    useLive(allowed('delivery.articles.view') ? 'delivery' : null, list.reload);
    const manages = allowed('delivery.workflow.manage');
    const generation = useGeneration(workspaceSlug, (answer) => {
        setFeedback({ message: answer.message, tone: answer.status === 'done' ? 'success' : 'error' });
        list.reload();
    });
    const writing = (entry, kind) => generation.running.some((run) => run.note === `${kind}:${entry.id}`) || Boolean(entry.article?.generations?.some((run) => run.kind === kind && ['queued', 'running'].includes(run.status)));
    const articleUrl = (articleId) => `${base}/clients/${client.slug}/articles/${articleId}`;

    useEffect(() => {
        if (!allowed('delivery.pillars.view')) return;
        getPillars(workspaceSlug, client.id).then((response) => setPillars(response.data || [])).catch(() => setPillars([]));
    }, [workspaceSlug, client.id]);

    async function remove(entry) {
        try {
            await deleteCalendarEntry(workspaceSlug, client.id, entry.id);
            setFeedback({ message: 'Calendar entry deleted.', tone: 'success' });
            list.reload();
        } catch (error) {
            setFeedback({ message: error.message, tone: 'error' });
        }
    }

    async function release(entry) {
        try {
            const { data } = await releaseCalendarEntry(workspaceSlug, client.id, entry.id);
            saved(null, data.awaits_release ? 'The client sees it once their Team Leader releases it.' : 'The client can see it now.');
        } catch (error) {
            setFeedback({ message: error.message, tone: 'error' });
        }
    }

    async function start(entry) {
        try {
            const response = await startCalendarEntry(workspaceSlug, client.id, entry.id);
            window.location.assign(`${base}/editor/${response.data.id}`);
        } catch (error) {
            setFeedback({ message: error.message, tone: 'error' });
        }
    }

    /** Starts the piece when needed. The answer arrives in the row. */
    async function generate(entry, kind, replace) {
        try {
            const { data } = await (kind === 'brief' ? generateEntryBrief(workspaceSlug, client.id, entry.id, replace) : generateForPiece(workspaceSlug, entry.article.id, kind, replace));
            generation.follow(data, `${kind}:${entry.id}`);
            setFeedback({ message: `Claude is writing the ${kind} of "${entry.title}". You can keep working.`, tone: 'success' });
        } catch (error) {
            setFeedback({ message: error.message, tone: 'error' });
        }
    }

    // What was still being written when the page was opened.
    useEffect(() => list.rows.forEach((entry) => entry.article?.generations?.filter((run) => ['queued', 'running'].includes(run.status)).forEach((run) => generation.follow(run, `${run.kind}:${entry.id}`))), [list.rows]);

    function saved(entry, message) {
        setModal(null);
        setFeedback({ message, tone: 'success' });
        list.reload();
    }

    const actions = (entry) => calendarActions(entry, {
        articleUrl,
        editorUrl: (articleId) => `${base}/editor/${articleId}`,
        onAssign: manages && allowed('delivery.articles.assign') ? (item) => setModal({ type: 'assign', entry: item }) : null,
        canCreateArticle,
        onView: (item) => setModal({ type: 'details', entry: item }),
        onEdit: (item) => setModal({ type: 'form', entry: item }),
        onDelete: remove,
        onRelease: release,
        onStart: manages ? start : null,
        onCreateArticle: (item) => window.location.assign(`${base}/clients/${client.slug}/articles/create?calendar_entry=${item.id}`),
    });
    const types = list.meta?.types || {};
    const total = Object.values(types).reduce((sum, count) => sum + count, 0);
    const tabs = [{ value: '', label: 'All', count: total }, ...(options.content_types || []).filter((type) => types[type.value] || type.value === list.filters.type).map((type) => ({ ...type, count: types[type.value] || 0 }))];
    const View = view === 'agenda' ? CalendarAgenda : CalendarTable;

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {allowed('reporting.performance.view') ? <PlanFromKeywords client={client} base={base} workspaceSlug={workspaceSlug} onPlanned={(message) => saved(null, message)} onError={(message) => setFeedback({ message, tone: 'error' })} /> : null}
            {tabs.length > 2 ? (
                <div className="tabs" role="tablist" aria-label="Content types">
                    {tabs.map((item) => <button key={item.value} className={`tab${list.filters.type === item.value ? ' is-active' : ''}`} type="button" role="tab" aria-selected={list.filters.type === item.value} onClick={() => list.setFilter('type', item.value)}>{item.label} <span className="count-pill">{item.count}</span></button>)}
                </div>
            ) : null}
            <FilterBar>
                <SearchInput value={list.filters.search} onChange={(value) => list.setFilter('search', value)} placeholder="Search titles and keywords" />
                <Select label="Status" value={list.filters.status} onChange={(event) => list.setFilter('status', event.target.value)} options={[{ value: '', label: 'Any status' }, ...(options.content_calendar_statuses || [])]} />
                <Select label="Writer" value={list.filters.writer} onChange={(event) => list.setFilter('writer', event.target.value)} options={[{ value: '', label: 'Anyone' }, { value: 'me', label: 'Assigned to me' }, ...writers]} />
                <Select label="Pillar" value={list.filters.pillar} onChange={(event) => list.setFilter('pillar', event.target.value)} options={[{ value: '', label: 'All pillars' }, ...pillars.map((pillar) => ({ value: pillar.id, label: pillar.name }))]} />
                <Input icon={CalendarRange} type="date" label="From" value={list.filters.from} onChange={(event) => list.setFilter('from', event.target.value)} />
                <Input icon={CalendarRange} type="date" label="To" value={list.filters.to} onChange={(event) => list.setFilter('to', event.target.value)} />
            </FilterBar>
            <div className="between-row">
                <div className="inline-actions" role="group" aria-label="Calendar view">
                    <Button icon={CalendarRange} variant={view === 'agenda' ? 'primary' : 'secondary'} onClick={() => setView('agenda')} aria-pressed={view === 'agenda'}>By month</Button>
                    <Button icon={List} variant={view === 'list' ? 'primary' : 'secondary'} onClick={() => setView('list')} aria-pressed={view === 'list'}>List</Button>
                </div>
                <div className="inline-actions">
                    <Button icon={Download} variant="secondary" onClick={() => setModal({ type: 'export' })}>Export</Button>
                    {list.meta?.can_create ? <Button icon={Plus} variant="accent" onClick={() => setModal({ type: 'form', entry: null })}>Plan content</Button> : null}
                </div>
            </div>
            {list.error ? <ErrorState title="Could not load the content calendar" copy={list.error} /> : null}
            {list.loading ? <LoadingState label="Loading content calendar" /> : (
                <>
                    <View entries={list.rows} actions={actions} base={base} generate={manages && list.meta?.ai_available ? generate : null} writing={writing} onView={(entry) => setModal({ type: 'details', entry })} />
                    <Pagination meta={list.meta} onPageChange={list.setPage} />
                </>
            )}
            {modal?.type === 'export' ? <CalendarExportModal client={client} filters={list.filters} onClose={() => setModal(null)} /> : null}
            {modal?.type === 'form' ? (
                <CalendarFormModal client={client} entry={modal.entry} pillars={pillars} writers={writers} onClose={() => setModal(null)} onSaved={saved} />
            ) : null}
            {modal?.type === 'assign' && modal.entry.article?.stage_key ? <AssignWriterModal pieceId={modal.entry.article.id} title={modal.entry.title} currentId={modal.entry.assigned_writer_id} onClose={() => setModal(null)} onAssigned={(writer) => saved(null, `Assigned to ${writer.name}.`)} /> : null}
            {modal?.type === 'assign' && !modal.entry.article?.stage_key ? (
                <FormModal title="Assign a writer" description={modal.entry.title} submitLabel="Assign" fields={[{ name: 'assigned_writer_id', label: 'Writer', type: 'select', value: modal.entry.assigned_writer_id, options: [{ value: '', label: 'Unassigned' }, ...writers] }]} onClose={() => setModal(null)} onSubmit={async (values) => {
                    await updateCalendarEntry(workspaceSlug, client.id, modal.entry.id, values);
                    saved(null, 'Writer saved. They are told when the piece starts.');
                }} />
            ) : null}
            {modal?.type === 'details' ? (
                <CalendarDetailsModal entry={modal.entry} articleUrl={articleUrl} onClose={() => setModal(null)} onEdit={(entry) => setModal({ type: 'form', entry })} />
            ) : null}
        </div>
    );
}
