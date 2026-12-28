import React from 'react';
import PageHeader from '@/components/layout/PageHeader';
import Card from '@/components/ui/Card';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import { usePermissions } from '@/hooks/usePermissions';
import { useUrlTab } from '@/hooks/useUrlTab';
import { useWorkspace } from '@/hooks/useWorkspace';
import AiCosts from '@/pages/accounting/components/AiCosts';
import Costs from '@/pages/accounting/components/Costs';
import ExchangeRates from '@/pages/accounting/components/ExchangeRates';
import Invoices from '@/pages/accounting/components/Invoices';
import Revenue from '@/pages/accounting/components/Revenue';
import WriterInvoices from '@/pages/accounting/components/WriterInvoices';

const PANELS = { Invoices, Writers: WriterInvoices, Revenue, Costs, 'Exchange rates': ExchangeRates, 'AI costs': AiCosts };

export default function Accounting({ action = null }) {
    const { can } = usePermissions();
    const { workspaceName } = useWorkspace();
    const tabs = [can('money.invoices.view') && 'Invoices', can('money.writer_invoices.view') && 'Writers', can('money.revenue.view') && 'Revenue', can('money.revenue.view') && 'Costs', can('money.invoices.view') && 'Exchange rates', can('reporting.ai_costs.view') && 'AI costs'].filter(Boolean);
    const [tab, setTab] = useUrlTab(tabs);
    const Panel = PANELS[tab];

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Accounting" description="Client invoices, writer invoices and revenue. A draft can be created in Xero once it is connected." action={action} />
            <Card>
                <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Accounting sections" />
                <TabPanel tab={tab}><div className="card-pad"><Panel /></div></TabPanel>
            </Card>
        </div>
    );
}
