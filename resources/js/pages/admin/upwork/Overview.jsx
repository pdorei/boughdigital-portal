import React, { useCallback, useEffect, useState } from 'react';
import { RefreshCw } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import MetricCard from '@/components/ui/MetricCard';
import Table from '@/components/ui/Table';
import PageHeader from '@/components/layout/PageHeader';
import { getUpworkOverview } from '@/api/upwork';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import CheckForJobs from '@/pages/admin/upwork/components/CheckForJobs';
import { statusLabel } from '@/pages/admin/upwork/utils';
import { formatNumber } from '@/utils/formatNumber';

export default function UpworkOverview() {
    const { options } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const [data, setData] = useState(null);
    const [error, setError] = useState(null);
    const [refreshing, setRefreshing] = useState(false);

    const load = useCallback(async () => {
        setRefreshing(true);
        try {
            setData((await getUpworkOverview()).data);
            setError(null);
        } catch (apiError) {
            setError(apiError.message);
        } finally {
            setRefreshing(false);
        }
    }, []);

    useEffect(() => {
        load();
    }, [load]);

    if (error && !data) return <ErrorState title="Could not load the Upwork overview" copy={error} />;
    if (!data) return <LoadingState label="Loading Upwork overview" variant="cards" />;

    const { stats, automation } = data;
    const budget = automation.api_budget;
    const warnings = [
        automation.driver_problem ? { tone: 'error', text: automation.driver_problem } : null,
        budget?.cooling_down_until && new Date(budget.cooling_down_until) > new Date() ? { tone: 'warning', text: `Upwork rate-limited the account. No Upwork calls until ${formatDateTime(budget.cooling_down_until)}.` } : null,
        budget && budget.discovery_calls_today >= budget.discovery_limit ? { tone: 'warning', text: `Today's search budget (${budget.discovery_limit} Upwork API calls) is used up. Searches resume tomorrow.` } : null,
        automation.driver === 'fake' ? { tone: 'info', text: 'Fixture mode: jobs come from local test data and no Upwork API calls are made.' } : null,
        !automation.upwork_connected ? { tone: 'warning', text: 'Upwork is not connected.', href: '/admin/connections', link: 'Open Connections' } : null,
        !automation.claude_connected ? { tone: 'warning', text: 'Claude is not connected, so new jobs go to review without a fit score.', href: '/admin/connections', link: 'Open Connections' } : null,
        automation.claude_connected && automation.claude_budget_remaining_usd !== null && automation.claude_budget_remaining_usd <= 0 ? { tone: 'warning', text: 'The monthly Claude cap has been reached. Fit checks and drafts are paused.' } : null,
        automation.connects_blocked ? { tone: 'warning', text: `${automation.connects_blocked} New proposals are not being drafted.` } : null,
        automation.enabled_categories === 0 ? { tone: 'warning', text: 'No category is enabled, so there is nothing to search for.', href: '/admin/upwork/categories', link: 'Open Categories' } : null,
        stats.unknown_proposals ? { tone: 'warning', text: `${stats.unknown_proposals} sent proposal(s) could not be confirmed by Upwork. Check them on Upwork and record whether they were sent.`, href: '/admin/upwork/proposals?tab=outcome-unknown', link: 'Open proposals' } : null,
    ].filter(Boolean);

    return (
        <div className="page-stack">
            <PageHeader
                eyebrow="Upwork"
                title="Overview"
                description="Upwork is checked when you press Check for new jobs. Automatic checking is coming later." 
                action={(
                    <div className="inline-actions check-header-actions">
                        <Button variant="secondary" icon={RefreshCw} onClick={load} disabled={refreshing}>{refreshing ? 'Refreshing...' : 'Refresh'}</Button>
                        <CheckForJobs onFinished={load} />
                    </div>
                )}
            />
            {warnings.map((warning) => (
                <div key={warning.text} className={`notice notice-${warning.tone}`}>
                    {warning.text} {warning.href ? <a className="strong-link" href={warning.href}>{warning.link}</a> : null}
                </div>
            ))}

            <div className="grid-stats">
                <MetricCard label="Jobs found today" value={formatNumber(stats.jobs_found_today)} note={`${stats.runs_today} checks, ${stats.api_calls_today}${budget ? ` of ${budget.daily_limit}` : ''} Upwork API calls`} />
                <MetricCard label="Awaiting review" value={formatNumber(stats.awaiting_review)} note="Yes / No decisions" />
                <MetricCard label="Open proposals" value={formatNumber(stats.open_proposals)} note="Pending or approved" />
                <MetricCard label="Sent today" value={formatNumber(stats.sent_today)} note={`${stats.connects_used_today} Connects recorded`} />
                <MetricCard label="Errors today" value={formatNumber(stats.errors_today)} note="Failed, partial or rate-limited checks" />
            </div>

            <Card title="Recent checks">
                {data.recent_runs.length ? (
                    <Table
                        rowKey={(run) => run.id}
                        rows={data.recent_runs}
                        columns={[
                            { key: 'started_at', label: 'Started', cellClassName: 'cell-nowrap', render: (run) => formatDateTime(run.started_at) },
                            { key: 'status', label: 'Status', render: (run) => <Badge status={run.status}>{statusLabel(options, 'upwork_run_statuses', run.status)}</Badge> },
                            { key: 'scope', label: 'Checked', render: (run) => run.scope || (run.trigger === 'manual' ? 'Manual' : 'Schedule') },
                            {
                                key: 'api_calls',
                                label: 'API calls',
                                render: (run) => <span title={`${run.search_calls} search, ${run.detail_calls} details`}>{run.api_calls} <span className="muted text-sm">({run.search_calls} + {run.detail_calls})</span></span>,
                            },
                            { key: 'jobs_found', label: 'Found' },
                            { key: 'jobs_new', label: 'New' },
                            { key: 'skipped', label: 'Skipped' },
                            { key: 'claude_tokens_used', label: 'Claude tokens', render: (run) => formatNumber(run.claude_tokens_used) },
                            {
                                key: 'errors',
                                label: 'Errors',
                                render: (run) => (run.errors.length ? <span title={run.errors.map((item) => item.message).join('\n')}>{run.errors[0].message}{run.errors.length > 1 ? ` (+${run.errors.length - 1})` : ''}</span> : <span className="muted">None</span>),
                            },
                        ]}
                    />
                ) : <EmptyState title="No checks yet" copy="Press Check for new jobs to search Upwork." />}
            </Card>
        </div>
    );
}
