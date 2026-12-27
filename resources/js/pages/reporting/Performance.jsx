import React, { useState } from 'react';
import { BarChart3, CalendarDays, FileSpreadsheet, FileUp, Lightbulb, Plus, RefreshCw, Search } from 'lucide-react';
import { planKeywords } from '@/api/delivery';
import { findKeywordGap, followKeyword, getPerformance, getReportingClients, importMetrics, importPerformance, readSemrush, trackKeyword, untrackKeyword } from '@/api/reporting';
import FormModal from '@/components/forms/FormModal';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import RowActions from '@/components/ui/RowActions';
import { usePermissions } from '@/hooks/usePermissions';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';
import PerformanceDashboard from '@/pages/reporting/PerformanceDashboard';

const INTENTS = ['informational', 'commercial', 'transactional', 'navigational'].map((value) => ({ value, label: value[0].toUpperCase() + value.slice(1) }));

export default function Performance() {
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { busy, feedback, notify, run } = useAction();
    const { can } = usePermissions();
    const [tab] = useState(() => (new URLSearchParams(window.location.search).get('tab') === 'gap' ? 'Gap analysis' : undefined));
    const clients = useResource(() => getReportingClients(workspaceSlug));
    const [chosen, setChosen] = useState(() => new URLSearchParams(window.location.search).get('client') || '');
    const client = chosen || clients.data?.[0]?.value || '';
    const resource = useResource(() => (client ? getPerformance(workspaceSlug, client) : Promise.resolve({ data: null })), [client]);
    const [modal, setModal] = useState(null);

    function choose(id) {
        setChosen(id);
        const url = new URL(window.location.href);
        url.searchParams.set('client', id);
        window.history.replaceState(null, '', url);
    }

    async function untrack(keyword) {
        const response = await run(() => untrackKeyword(workspaceSlug, client, keyword.id), 'Keyword removed.');
        if (response) resource.setData(response.data);
    }

    async function follow(keyword, on) {
        const response = await run(() => (keyword.id ? followKeyword(workspaceSlug, client, keyword.id, on) : trackKeyword(workspaceSlug, client, keyword)), on ? 'Keyword followed.' : 'Keyword no longer followed.');
        if (response) resource.setData(response.data);

        return Boolean(response);
    }

    async function readNow() {
        const response = await run(() => readSemrush(workspaceSlug, client));
        setModal(null);
        if (response) notify(response.data.message);
    }

    async function plan(ids) {
        const response = await run(() => planKeywords(workspaceSlug, client, ids));
        if (response) notify(response.data.added ? `${response.data.added} keywords added to the calendar.` : 'These keywords already have a piece or a planned entry.');
    }

    async function findGap() {
        const response = await run(() => findKeywordGap(workspaceSlug, client));
        setModal(null);
        if (response) notify(response.data.message);
    }

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={workspaceName} title="Performance" description="Keyword positions and published content for each client." />
            <Resource resource={clients} label="Loading clients">
                {(choices) => (choices.length ? (
                    <>
                        <div className="filter-bar">
                            <Select label="Client" value={client} onChange={(event) => choose(event.target.value)} options={choices} />
                            {resource.data?.can_update ? <div className="inline-actions"><Button icon={FileUp} variant="accent" onClick={() => setModal('import')}>Import positions</Button><Button icon={FileUp} variant="secondary" onClick={() => setModal('metrics')}>Import traffic</Button><Button icon={Plus} variant="secondary" onClick={() => setModal('track')}>Track keyword</Button>{resource.data.gap_search ? <RowActions label="Open Semrush actions" actions={[{ label: 'Read Semrush now', icon: RefreshCw, onClick: () => setModal('read') }, { label: 'Find keyword gap', icon: Search, onClick: () => setModal('gap') }, { label: 'Find keyword ideas', icon: Lightbulb, onClick: () => setModal('ideas') }]} /> : null}</div> : null}
                        </div>
                        <Card><Resource resource={resource} label="Loading performance">{(data) => <PerformanceDashboard key={client} data={data} initialTab={tab} onUntrack={data.can_update ? untrack : null} onFollow={data.can_update ? follow : null} onPlan={can('delivery.calendar.create') ? plan : null} onChanged={resource.reload} />}</Resource></Card>
                    </>
                ) : <Card><EmptyState icon={BarChart3} title="No clients" copy="Clients you can access appear here." /></Card>)}
            </Resource>
            {modal === 'import' ? (
                <FormModal
                    title="Import positions"
                    description="CSV or Excel with a Keyword column. Position, Volume, KD, CPC, Intent, URL, Brand, Cluster and Gap type are read when present. A column named after a competitor's domain holds that competitor's position. Importing the same date again corrects it."
                    fields={[{ name: 'file', label: 'File', type: 'file', icon: FileSpreadsheet, accept: '.csv,.txt,.xlsx', required: true }, { name: 'date', label: 'Date of these positions', type: 'date', icon: CalendarDays, value: new Date().toLocaleDateString('en-CA'), required: true }, { name: 'semrush', label: 'This file is an export of Semrush. Its figures are removed after a month, and Claude does not read them.', type: 'checkbox' }]}
                    submitLabel="Import"
                    onClose={() => setModal(null)}
                    onSubmit={async (values) => {
                        const form = new FormData();
                        form.set('file', values.file);
                        form.set('date', values.date);
                        form.set('semrush', values.semrush ? '1' : '0');
                        const { data } = await importPerformance(workspaceSlug, client, form);
                        setModal(null);
                        notify(`${data.saved} keywords imported${data.skipped ? `, ${data.skipped} rows skipped` : ''}.`);
                        resource.reload();
                    }}
                />
            ) : null}
            {modal === 'metrics' ? (
                <FormModal
                    title="Import traffic"
                    description="CSV or Excel with a Date column and one or more of Visits, Clicks, Impressions and Enquiries. Importing the same date again corrects it."
                    fields={[{ name: 'file', label: 'File', type: 'file', icon: FileSpreadsheet, accept: '.csv,.txt,.xlsx', required: true }]}
                    submitLabel="Import"
                    onClose={() => setModal(null)}
                    onSubmit={async (values) => {
                        const form = new FormData();
                        form.set('file', values.file);
                        const { data } = await importMetrics(workspaceSlug, client, form);
                        setModal(null);
                        notify(`${data.saved} figures imported${data.skipped ? `, ${data.skipped} rows skipped` : ''}.`);
                        resource.reload();
                    }}
                />
            ) : null}
            {modal === 'gap' ? (
                <ConfirmDialog
                    title="Find the keyword gap?"
                    description={resource.data.gap_search.competitors.length ? `Semrush looks for keywords these competitors rank for and the client does not: ${resource.data.gap_search.competitors.join(', ')}. This uses up to ${formatNumber(resource.data.gap_search.cost)} of the ${formatNumber(resource.data.gap_search.remaining)} units left this month.` : 'Add a competitor with a website to the client first.'}
                    confirmLabel="Find keywords"
                    variant="accent"
                    loading={Boolean(busy)}
                    onCancel={() => setModal(null)}
                    onConfirm={findGap}
                />
            ) : null}
            {modal === 'read' ? (
                <ConfirmDialog
                    title="Read Semrush now?"
                    description={resource.data.gap_search.has_website ? `Every keyword this client ranks for joins the list, with its position. This uses up to ${formatNumber(resource.data.gap_search.sync_cost)} of the ${formatNumber(resource.data.gap_search.remaining)} units left this month.` : 'Add the website of the client first.'}
                    confirmLabel="Read now"
                    variant="accent"
                    loading={Boolean(busy)}
                    onCancel={() => setModal(null)}
                    onConfirm={readNow}
                />
            ) : null}
            {modal === 'ideas' ? (
                <FormModal
                    title="Find keyword ideas"
                    description={`Semrush looks up what people also search for. New keywords join the list, and nobody follows them until you choose to. This uses up to ${formatNumber(resource.data.gap_search.ideas_cost)} of the ${formatNumber(resource.data.gap_search.remaining)} units left this month.`}
                    fields={[{ name: 'topic', label: 'Topic', icon: Lightbulb, required: true, maxLength: 100 }]}
                    submitLabel="Find ideas"
                    onClose={() => setModal(null)}
                    onSubmit={async ({ topic }) => { const { data } = await readSemrush(workspaceSlug, client, topic); setModal(null); notify(data.message); }}
                />
            ) : null}
            {modal === 'track' ? (
                <FormModal
                    title="Track a keyword"
                    fields={[{ name: 'keyword', label: 'Keyword', icon: Search, required: true }, { name: 'volume', label: 'Searches a month', type: 'number', min: 0, icon: Search, half: true }, { name: 'intent', label: 'Intent', type: 'select', options: [{ value: '', label: 'Not set' }, ...INTENTS], half: true }, { name: 'is_brand', label: 'Contains the brand name', type: 'checkbox' }]}
                    submitLabel="Track"
                    onClose={() => setModal(null)}
                    onSubmit={async (values) => {
                        const response = await trackKeyword(workspaceSlug, client, values);
                        resource.setData(response.data);
                        setModal(null);
                        notify('Keyword added.');
                    }}
                />
            ) : null}
        </div>
    );
}
