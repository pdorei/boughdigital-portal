import React from 'react';
import DisplayField from '@/components/forms/DisplayField';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import { statusLabel } from '@/pages/admin/upwork/utils';

const UNFINISHED = ['queued', 'running'];

/** The last check, the next one, and whether the background work that does them is alive. */
export default function LastCheck({ data }) {
    const { options } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { last_run: last, automation, processes } = data;
    const asleep = processes.filter((process) => !process.ok);
    const automatic = automation.enabled && automation.automatic_available;

    return (
        <div className="card-pad form-stack">
            {last?.errors.length ? (
                <div className="notice notice-warning" role="status">
                    <strong>Last check: {statusLabel(options, 'upwork_run_statuses', last.status)}.</strong> {last.errors[0].message}{last.errors.length > 1 ? ` (and ${last.errors.length - 1} more)` : ''}
                </div>
            ) : null}
            {asleep.length ? (
                <div className="notice notice-warning" role="status">
                    {asleep.map((process) => `${process.label} last seen: ${formatDateTime(process.seen_at, 'never')}.`).join(' ')} A check waits until both run. The commands are in docs/upwork-go-live.md.
                </div>
            ) : null}
            <div className="field-grid">
                <DisplayField label="Last check">{last ? `${formatDateTime(last.started_at)}, ${statusLabel(options, 'upwork_run_statuses', last.status)}` : 'Never'}</DisplayField>
                <DisplayField label="Result">{last && !UNFINISHED.includes(last.status) ? `${last.jobs_found} found, ${last.jobs_new} new. ${last.result || ''}` : 'None yet'}</DisplayField>
                <DisplayField label="Next check">{automatic ? formatDateTime(automation.next_run_at, 'Within a minute') : 'Automatic checks are off. Press Check for new jobs.'}</DisplayField>
                {processes.map((process) => <DisplayField key={process.label} label={`${process.label} last seen`}>{formatDateTime(process.seen_at, 'Never')}</DisplayField>)}
            </div>
        </div>
    );
}
