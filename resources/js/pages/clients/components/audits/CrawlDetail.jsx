import React, { useState } from 'react';
import { Calendar, ListChecks, X } from 'lucide-react';
import { createCrawlTasks, getCrawl, getCrawlPages } from '@/api/audits';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import DetailList from '@/components/ui/DetailList';
import Modal from '@/components/ui/Modal';
import Pagination from '@/components/ui/Pagination';
import Resource from '@/components/ui/Resource';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

function IssuePages({ client, crawlId, issue, onClose }) {
    const { workspaceSlug } = useWorkspace();
    const [page, setPage] = useState(1);
    const resource = useResource(() => getCrawlPages(workspaceSlug, client.id, crawlId, issue.key, page), [page]);

    return (
        <Modal title={issue.label} description={issue.fix} onClose={onClose} wide>
            <Resource resource={resource} label="Loading addresses">
                {(rows) => (
                    <>
                        <Table rows={rows} rowKey={(row) => row.id} columns={[
                            { key: 'url', label: 'Address', cellClassName: 'cell-break', render: (row) => <>{row.url}{row.title ? <span className="cell-sub">{row.title}</span> : null}</> },
                            { key: 'status_code', label: 'Status', render: (row) => row.status_code ?? '—' },
                            { key: 'words', label: 'Words', render: (row) => row.words ?? '—' },
                        ]} />
                        <Pagination meta={{ ...resource.response.meta, refreshing: resource.loading }} onPageChange={setPage} />
                    </>
                )}
            </Resource>
        </Modal>
    );
}

/** One crawl: what was found, what changed, and next to competitors. */
export default function CrawlDetail({ client, crawlId, assignees = [], canCreateTasks, onClose }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { feedback, notify } = useAction();
    const [chosen, setChosen] = useState([]);
    const [modal, setModal] = useState(null);
    const resource = useResource(() => getCrawl(workspaceSlug, client.id, crawlId), [crawlId]);
    const toggle = (key) => setChosen((current) => (current.includes(key) ? current.filter((item) => item !== key) : [...current, key]));

    async function makeTasks(values) {
        const response = await createCrawlTasks(workspaceSlug, client.id, crawlId, { issues: chosen, ...values });
        resource.setData(response.data);
        setChosen([]);
        setModal(null);
        notify(response.data.created === 1 ? '1 task created.' : `${response.data.created} tasks created.`);
    }

    return (
        <Card title="Results" flat action={<Button icon={X} variant="ghost" onClick={onClose}>Close results</Button>}>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading results">
                {(crawl) => {
                    const found = crawl.issues.filter((issue) => issue.count > 0 || issue.before > 0);
                    const unchecked = crawl.issues.filter((issue) => issue.count === null);

                    return (
                        <div className="page-stack">
                            <DetailList items={[
                                { label: 'Website', value: crawl.site }, { label: 'Crawled', value: formatDate(crawl.crawled_on) }, { label: 'Addresses', value: crawl.pages.toLocaleString() },
                                { label: 'Pages Google may show', value: crawl.totals.checked?.toLocaleString() ?? '—' }, { label: 'Average words', value: crawl.totals.average_words ?? '—' },
                                crawl.previous ? { label: `Since ${formatDate(crawl.previous.crawled_on)}`, value: `${crawl.previous.new_pages} new and ${crawl.previous.gone_pages} gone addresses` } : null,
                            ]} />
                            {canCreateTasks && !crawl.competitor && found.length ? (
                                <div className="inline-actions">
                                    <Button icon={ListChecks} disabled={!chosen.length} onClick={() => setModal({ type: 'tasks' })}>Create tasks{chosen.length ? ` (${chosen.length})` : ''}</Button>
                                    <span className="muted text-sm">Choose problems in the list. Each one becomes a task.</span>
                                </div>
                            ) : null}
                            {found.length ? (
                                <Table rows={found} rowKey={(issue) => issue.key} columns={[
                                    { key: 'label', label: 'Problem', render: (issue) => (
                                        <>
                                            {canCreateTasks && !crawl.competitor && issue.count > 0 && !issue.task_id ? <label className="checkbox-row"><input type="checkbox" checked={chosen.includes(issue.key)} onChange={() => toggle(issue.key)} /><strong>{issue.label}</strong></label> : <strong>{issue.label}</strong>}
                                            <span className="cell-sub">{issue.why}{issue.task_id ? ' A task exists.' : ''}</span>
                                        </>
                                    ) },
                                    { key: 'severity', label: 'Importance', render: (issue) => <Badge status={issue.severity}>{issue.severity_label}</Badge> },
                                    { key: 'count', label: 'Addresses', render: (issue) => (issue.count ? <Button variant="ghost" aria-label={`Show addresses: ${issue.label}`} onClick={() => setModal({ type: 'pages', issue })}>{issue.count.toLocaleString()}</Button> : issue.count ?? 'Not checked') },
                                    ...(crawl.previous ? [
                                        { key: 'before', label: 'Before', render: (issue) => issue.before ?? '—' },
                                        { key: 'fixed', label: 'Solved', render: (issue) => issue.fixed ?? '—' },
                                        { key: 'added', label: 'New', render: (issue) => issue.added ?? '—' },
                                    ] : []),
                                ]} />
                            ) : <p className="muted">The rules we could check found no problem.</p>}
                            {unchecked.length ? <p className="muted text-sm">Not checked, because the file has no column for it: {unchecked.map((issue) => issue.label).join(', ')}.</p> : null}
                            {crawl.competitors.map((rival) => (
                                <Card key={rival.id} title={`Next to ${rival.competitor}`} flat>
                                    <p className="muted text-sm">Share of all addresses with this problem. Their crawl is from {formatDate(rival.crawled_on)} and has {rival.pages.toLocaleString()} addresses.</p>
                                    {rival.shares.length ? <Table rows={rival.shares} rowKey={(row) => row.key} columns={[{ key: 'label', label: 'Problem' }, { key: 'ours', label: client.name, render: (row) => `${row.ours}%` }, { key: 'theirs', label: rival.competitor, render: (row) => `${row.theirs}%` }]} /> : <p className="muted">Nothing to compare.</p>}
                                </Card>
                            ))}
                            {modal?.type === 'pages' ? <IssuePages client={client} crawlId={crawlId} issue={modal.issue} onClose={() => setModal(null)} /> : null}
                            {modal?.type === 'tasks' ? (
                                <FormModal title="Create tasks" description={`Each task lists up to ${crawl.limits.task_urls} addresses.`} submitLabel="Create tasks" fields={[
                                    { name: 'assigned_to', label: 'Assignee', type: 'select', options: [{ value: '', label: 'Nobody yet' }, ...assignees] }, { name: 'due_date', label: 'Due date', type: 'date', icon: Calendar },
                                ]} onClose={() => setModal(null)} onSubmit={makeTasks} />
                            ) : null}
                        </div>
                    );
                }}
            </Resource>
        </Card>
    );
}
