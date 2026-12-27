import React from 'react';
import { Sparkles } from 'lucide-react';
import { getAiCosts } from '@/api/reporting';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import MoreTable from '@/components/ui/MoreTable';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';
import { formatMoney } from '@/utils/money';

export default function AiCosts() {
    const { workspaceSlug } = useWorkspace();
    const resource = useResource(() => getAiCosts(workspaceSlug));

    return (
        <Resource resource={resource} label="Loading AI costs">
            {(rows) => (rows.length ? (
                <>
                    <p className="muted">This month, worked out from the tokens used. Claude is paid in US dollars; the AUD amount uses the exchange rate of each week.</p>
                    <MoreTable rows={rows} rowKey={(row) => row.client} columns={[{ key: 'client', label: 'Client' }, { key: 'runs', label: 'Runs', render: (row) => formatNumber(row.runs) }, { key: 'tokens', label: 'Tokens', render: (row) => formatNumber(row.tokens) }, { key: 'cost_aud', label: 'Cost', cellClassName: 'cell-nowrap', render: (row) => <>{row.cost_aud === null ? 'No exchange rate' : formatMoney(row.cost_aud, 'AUD', 2)}<span className="cell-sub">{formatMoney(row.cost_usd, 'USD', 4)}</span></> }]} />
                </>
            ) : <EmptyState icon={Sparkles} title="No AI use this month" copy="Costs appear here after the first AI step runs." />)}
        </Resource>
    );
}
