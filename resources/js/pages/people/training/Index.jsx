import React from 'react';
import PageHeader from '@/components/layout/PageHeader';
import Card from '@/components/ui/Card';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import { usePermissions } from '@/hooks/usePermissions';
import { useUrlTab } from '@/hooks/useUrlTab';
import { useWorkspace } from '@/hooks/useWorkspace';
import Modules from '@/pages/people/training/Modules';
import Policies from '@/pages/people/training/Policies';

export default function Training() {
    const { can } = usePermissions();
    const { workspaceName } = useWorkspace();
    const tabs = [can('people.training.view') && 'Training', can('people.policies.view') && 'Policies'].filter(Boolean);
    const [tab, setTab] = useUrlTab(tabs);

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Training and policies" description="Modules to complete, and policies, procedures and company documents to read and confirm." />
            <Card>
                <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Training sections" />
                <TabPanel tab={tab}><div className="card-pad">{tab === 'Policies' ? <Policies /> : <Modules />}</div></TabPanel>
            </Card>
        </div>
    );
}
