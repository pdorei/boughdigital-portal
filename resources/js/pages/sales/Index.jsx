import React from 'react';
import { getSalesOptions } from '@/api/sales';
import PageHeader from '@/components/layout/PageHeader';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useUrlTab } from '@/hooks/useUrlTab';
import { useWorkspace } from '@/hooks/useWorkspace';
import BlockedAddresses from '@/pages/sales/components/BlockedAddresses';
import EmailTemplates from '@/pages/sales/components/EmailTemplates';
import LeadFinder from '@/pages/sales/components/LeadFinder';
import LeadManager from '@/pages/sales/components/LeadManager';
import NamedClients from '@/pages/sales/components/NamedClients';
import ProposalQueue from '@/pages/sales/components/ProposalQueue';
import SalesOverview from '@/pages/sales/components/SalesOverview';
import SalesResults from '@/pages/sales/components/SalesResults';
import SalesTypes from '@/pages/sales/components/SalesTypes';
import SendSchedule from '@/pages/sales/components/SendSchedule';

export default function Sales({ action = null }) {
    const { can } = usePermissions();
    const { workspaceName, workspaceSlug } = useWorkspace();
    const options = useResource(() => getSalesOptions(workspaceSlug));
    const tabs = [
        'Overview',
        'Leads',
        can('sales.proposals.view') && 'Proposals',
        can('sales.schedule.view') && 'Schedule',
        can('sales.schedule.view') && 'Texts',
        'Results',
        can('sales.finder.view') && 'Lead finder',
        can('sales.schedule.view') && 'Blocked addresses',
        can('sales.types.manage') && 'Sales types',
        can('sales.leads.delete') && can('workspace.clients.update') && 'Clients to name',
    ].filter(Boolean);
    const [tab, setTab] = useUrlTab(tabs);

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Sales" description="Leads, proposal pages and the daily send schedule." action={action} />
            {options.data?.live === false ? <p className="notice notice-warning" role="status">Test mode: no emails are being sent. Emails are recorded as simulated, and leads and results do not change.</p> : null}
            <Card>
                <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Sales sections" />
                <TabPanel tab={tab}>
                    <div className="card-pad">
                        <Resource resource={options} label="Loading sales">
                            {(choices) => (
                                <>
                                    {tab === 'Overview' ? <SalesOverview choices={choices} /> : null}
                                    {tab === 'Leads' ? <LeadManager choices={choices} onChoicesChanged={options.reload} /> : null}
                                    {tab === 'Proposals' ? <ProposalQueue choices={choices} /> : null}
                                    {tab === 'Schedule' ? <SendSchedule choices={choices} onChanged={options.reload} /> : null}
                                    {tab === 'Texts' ? <EmailTemplates /> : null}
                                    {tab === 'Results' ? <SalesResults /> : null}
                                    {tab === 'Blocked addresses' ? <BlockedAddresses /> : null}
                                    {tab === 'Clients to name' ? <NamedClients /> : null}
                                    {tab === 'Lead finder' ? <LeadFinder connected={choices.finder} types={choices.types} automatic={choices.automatic} /> : null}
                                    {tab === 'Sales types' ? <SalesTypes types={choices.types} onSaved={options.reload} /> : null}
                                </>
                            )}
                        </Resource>
                    </div>
                </TabPanel>
            </Card>
        </div>
    );
}
