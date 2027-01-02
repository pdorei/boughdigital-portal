import React, { useEffect, useState } from 'react';
import { ExternalLink, Eye, FileText, ListChecks, Send } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Pagination from '@/components/ui/Pagination';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import FilterBar from '@/components/forms/FilterBar';
import FormField from '@/components/forms/FormField';
import SearchInput from '@/components/forms/SearchInput';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import { draftUpworkProposal, getUpworkCategories, getUpworkJobs, sendUpworkJobToReview } from '@/api/upwork';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { useLive } from '@/hooks/useLive';
import { useWorkspace } from '@/hooks/useWorkspace';
import CheckForJobs from '@/pages/admin/upwork/components/CheckForJobs';
import JobDrawer from '@/pages/admin/upwork/components/JobDrawer';
import { budgetLabel, statusLabel } from '@/pages/admin/upwork/utils';
import ModeNotice from '@/pages/admin/upwork/components/ModeNotice';

const REVIEWABLE = ['new', 'skipped', 'rejected', 'expired', 'accepted'];

function withAll(options = [], label) {
    return [{ value: '', label }, ...options];
}

export default function UpworkJobs() {
    const { options } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const [openId, setOpenId] = useState(null);
    const [message, setMessage] = useState(null);
    const [error, setError] = useState(null);
    const [categories, setCategories] = useState([]);
    const [countries, setCountries] = useState([]);
    // Filters live in the URL (?category=content&job_type=fixed) so a view can be bookmarked.
    const list = usePaginatedList(async (params) => {
        const response = await getUpworkJobs(params);
        setCountries(response.filters?.countries || []);

        return response;
    }, {
        initialFilters: { search: '', category: '', job_type: '', country: '', status: '', fit_min: '', fit_max: '', date_from: '', date_to: '' },
        syncUrl: true,
    });
    useLive('upwork', list.reload);

    useEffect(() => {
        getUpworkCategories().then((response) => setCategories(response.data || [])).catch(() => setCategories([]));
    }, []);

    const categoryOptions = [
        { value: '', label: 'All categories' },
        ...categories.map((category) => ({ value: category.slug, label: category.enabled ? category.name : `${category.name} (disabled)` })),
        { value: 'none', label: 'No category' },
    ];
    const countryOptions = [{ value: '', label: 'All countries' }, ...countries.map((country) => ({ value: country, label: country }))];

    async function act(action) {
        setError(null);
        try {
            const response = await action();
            setMessage(response.message);
            list.reload();
        } catch (apiError) {
            setError(Object.values(apiError.errors || {})[0]?.[0] || apiError.message);
        }
    }

    return (
        <div className="page-stack">
            <PageHeader
                eyebrow="Upwork"
                title="Jobs" count={list.meta?.total}
                description="Every job found, with the decision behind it. The history stays until the removal of Upwork data is switched on in System settings; then a job is removed within 24 hours of the first read, unless a longer time was permitted."
                action={<CheckForJobs onFinished={list.reload} />}
            />
            <ModeNotice />
            <Toast message={message} />
            {error ? <Toast message={error} tone="error" /> : null}
            <FilterBar>
                <SearchInput value={list.filters.search} onChange={(value) => list.setFilter('search', value)} placeholder="Search title or keyword" />
                <Select label="Category" value={list.filters.category} options={categoryOptions} onChange={(event) => list.setFilter('category', event.target.value)} />
                <Select label="Payment type" value={list.filters.job_type} options={withAll(options.upwork_job_types, 'Fixed and hourly')} onChange={(event) => list.setFilter('job_type', event.target.value)} />
                <Select label="Country" value={list.filters.country} options={countryOptions} onChange={(event) => list.setFilter('country', event.target.value)} />
                <Select label="Status" value={list.filters.status} options={withAll(options.upwork_job_statuses, 'All statuses')} onChange={(event) => list.setFilter('status', event.target.value)} />
                <FormField label="Fit score from">
                    <span className="field-shell"><input type="number" min="0" max="100" inputMode="numeric" value={list.filters.fit_min} onChange={(event) => list.setFilter('fit_min', event.target.value)} aria-label="Minimum fit score" /></span>
                </FormField>
                <FormField label="Fit score to">
                    <span className="field-shell"><input type="number" min="0" max="100" inputMode="numeric" value={list.filters.fit_max} onChange={(event) => list.setFilter('fit_max', event.target.value)} aria-label="Maximum fit score" /></span>
                </FormField>
                <FormField label="Found from">
                    <span className="field-shell"><input type="date" value={list.filters.date_from} onChange={(event) => list.setFilter('date_from', event.target.value)} /></span>
                </FormField>
                <FormField label="Found to">
                    <span className="field-shell"><input type="date" value={list.filters.date_to} onChange={(event) => list.setFilter('date_to', event.target.value)} /></span>
                </FormField>
            </FilterBar>
            {list.error ? <ErrorState title="Could not load jobs" copy={list.error} /> : null}
            {list.loading ? <LoadingState label="Loading jobs" /> : (
                list.rows.length ? (
                    <Card>
                        <Table
                            rowKey={(job) => job.id}
                            rows={list.rows}
                            columns={[
                                {
                                    key: 'title',
                                    label: 'Job',
                                    render: (job) => (
                                        <button type="button" className="link-button table-title-button" onClick={() => setOpenId(job.id)}>{job.title}</button>
                                    ),
                                },
                                { key: 'category', label: 'Category', render: (job) => (job.category ? <Badge>{job.category.name}</Badge> : <span className="muted">None</span>) },
                                { key: 'country', label: 'Country', render: (job) => job.client?.country || '—' },
                                { key: 'budget', label: 'Budget', cellClassName: 'cell-nowrap', render: budgetLabel },
                                { key: 'posted_at', label: 'Posted', render: (job) => formatDateTime(job.posted_at, '—') },
                                { key: 'fit_score', label: 'Score', render: (job) => job.fit_score ?? '—' },
                                { key: 'status', label: 'Status', render: (job) => <Badge status={job.status}>{statusLabel(options, 'upwork_job_statuses', job.status)}</Badge> },
                                {
                                    key: 'actions',
                                    label: 'Actions',
                                    render: (job) => (
                                        <RowActions
                                            label={`Actions for ${job.title}`}
                                            actions={[
                                                { label: 'View', icon: Eye, onClick: () => setOpenId(job.id) },
                                                { label: 'Open in Upwork', icon: ExternalLink, href: job.url, external: true },
                                                REVIEWABLE.includes(job.status) && !job.proposal ? { label: 'Send to review', icon: Send, onClick: () => act(() => sendUpworkJobToReview(job.id)) } : null,
                                                job.status === 'accepted' && !job.proposal ? { label: 'Draft proposal', icon: FileText, onClick: () => act(() => draftUpworkProposal(job.id)) } : null,
                                            ]}
                                        />
                                    ),
                                },
                            ]}
                        />
                        <Pagination meta={list.meta} onPageChange={list.setPage} />
                    </Card>
                ) : <EmptyState icon={ListChecks} title="No jobs found" copy="No job matches these filters. Jobs appear here after a check for new jobs." />
            )}
            {openId ? <JobDrawer key={openId} jobId={openId} onClose={() => setOpenId(null)} /> : null}
        </div>
    );
}
