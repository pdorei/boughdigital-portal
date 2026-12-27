import React from 'react';
import { getRates } from '@/api/money';
import MoreTable from '@/components/ui/MoreTable';
import Resource from '@/components/ui/Resource';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

export default function ExchangeRates() {
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const resource = useResource(() => getRates(workspaceSlug));

    return (
        <div className="form-stack">
            <p className="muted">What one unit of each currency was worth in AUD. An invoice keeps the rate of the week it was issued in. The rate comes from Xero when it is connected and has an invoice in that currency. Otherwise a Super Admin enters it under Prompts and services.</p>
            <Resource resource={resource} label="Loading exchange rates">
                {(weeks) => {
                    const currencies = [...new Set(weeks.flatMap((week) => Object.keys(week.rates)))].sort();

                    return <MoreTable rows={weeks} empty="No rates entered yet." rowKey={(week) => week.week} columns={[{ key: 'week', label: 'Week of', cellClassName: 'cell-nowrap', render: (week) => formatDate(week.week) }, ...currencies.map((currency) => ({ key: currency, label: currency, render: (week) => (week.rates[currency] ? Number(week.rates[currency]) : '—') }))]} />;
                }}
            </Resource>
        </div>
    );
}
