import React, { useEffect, useState } from 'react';
import { Calendar, Eye, FileText, Trash2, Upload } from 'lucide-react';
import { deleteCrawl, getCrawls, uploadCrawl } from '@/api/audits';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import CrawlDetail from '@/pages/clients/components/audits/CrawlDetail';
import { todayIn } from '@/utils/date';

const POLL_MS = 4000;
const LABELS = { queued: 'Waiting', running: 'Reading', done: 'Read', failed: 'Not read' };

/** Uploaded Screaming Frog crawls of the client and its competitors. */
export default function WebsiteAudit({ client, assignees }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { feedback, notify, run } = useAction();
    const [uploading, setUploading] = useState(false);
    const [openId, setOpenId] = useState(null);
    const resource = useResource(() => getCrawls(workspaceSlug, client.id), [client.id]);
    const { response, reload } = resource;
    const waiting = (resource.data || []).some((row) => ['queued', 'running'].includes(row.status));

    useEffect(() => {
        if (!waiting || resource.loading) return undefined;
        const timer = window.setTimeout(reload, POLL_MS);

        return () => window.clearTimeout(timer);
    }, [waiting, resource.loading, reload]);

    async function upload(values) {
        const form = new FormData();
        Object.entries(values).forEach(([name, value]) => { if (value !== null) form.set(name, value); });
        await uploadCrawl(workspaceSlug, client.id, form);
        setUploading(false);
        notify('Crawl uploaded. It is read in the background.');
        reload();
    }

    async function remove(row) {
        const answer = await run(() => deleteCrawl(workspaceSlug, client.id, row.id), 'Crawl deleted.');
        if (answer) {
            setOpenId((current) => (current === row.id ? null : current));
            reload();
        }
    }

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Card title="Website crawls" flat action={response?.can.upload ? <Button icon={Upload} onClick={() => setUploading(true)}>Upload crawl</Button> : null}>
                <Resource resource={resource} label="Loading crawls">
                    {(rows) => (rows.length ? (
                        <Table rows={rows} rowKey={(row) => row.id} columns={[
                            { key: 'site', label: 'Website', cellClassName: 'cell-break', render: (row) => <><strong>{row.site || row.file_name}</strong><span className="cell-sub">{row.competitor ? `Competitor: ${row.competitor}` : 'Client'}</span></> },
                            { key: 'crawled_on', label: 'Crawled', cellClassName: 'cell-nowrap', render: (row) => formatDate(row.crawled_on) },
                            { key: 'pages', label: 'Addresses', render: (row) => (row.status === 'done' ? row.pages.toLocaleString() : '—') },
                            { key: 'high', label: 'Urgent problems', render: (row) => (row.high === null ? '—' : row.high.toLocaleString()) },
                            { key: 'status', label: 'Status', render: (row) => <><Badge status={row.status}>{LABELS[row.status]}</Badge>{row.status === 'failed' ? <span className="cell-sub">{row.message}</span> : null}</> },
                            { key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for the crawl of ${formatDate(row.crawled_on)}`} actions={[
                                row.status === 'done' ? { label: 'View results', icon: Eye, onClick: () => setOpenId(row.id) } : null,
                                response.can.upload ? { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: 'Delete this crawl?', description: 'Its results are deleted. Tasks and documents made from it stay.', confirmLabel: 'Delete crawl' }, onClick: () => remove(row) } : null,
                            ]} /> },
                        ]} />
                    ) : <EmptyState icon={FileText} title="No crawls yet" copy="Upload the export of Screaming Frog (Internal, All, as CSV)." />)}
                </Resource>
            </Card>
            {openId ? <CrawlDetail key={openId} client={client} crawlId={openId} assignees={assignees} canCreateTasks={Boolean(response?.can.tasks)} onClose={() => setOpenId(null)} /> : null}
            {uploading ? (
                <FormModal title="Upload a crawl" description="In Screaming Frog open Internal, choose All and export as CSV. Up to 20 MB and 50,000 addresses." submitLabel="Upload crawl" fields={[
                    { name: 'file', label: 'CSV file', type: 'file', icon: FileText, required: true, accept: '.csv,.txt' },
                    { name: 'crawled_on', label: 'Date of the crawl', type: 'date', icon: Calendar, required: true, value: todayIn() },
                    { name: 'competitor_id', label: 'Whose website', type: 'select', options: [{ value: '', label: `${client.name} (client)` }, ...(response?.competitors || [])] },
                ]} onClose={() => setUploading(false)} onSubmit={upload} />
            ) : null}
        </div>
    );
}
