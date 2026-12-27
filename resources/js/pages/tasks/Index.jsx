import React from 'react';
import Card from '@/components/ui/Card';
import PageHeader from '@/components/layout/PageHeader';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import { useUrlTab } from '@/hooks/useUrlTab';
import { useWorkspace } from '@/hooks/useWorkspace';
import TaskManager from '@/pages/tasks/components/TaskManager';
import TimeOverview from '@/pages/tasks/components/TimeOverview';

const TABS = ['Tasks', 'Hours'];

export default function TasksIndex({ base }) {
    const { pageData, workspaceName } = useWorkspace();
    const [tab, setTab] = useUrlTab(TABS);

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Tasks" description="Delivery work across the clients you can access." />
            <Card>
                <Tabs tabs={TABS} activeTab={tab} onChange={setTab} label="Task sections" />
                <TabPanel tab={tab}>
                    <div className="card-pad">{tab === 'Tasks' ? <TaskManager base={base} formOptions={pageData.form_options} showFilters syncUrl /> : <TimeOverview clients={pageData.form_options?.clients} />}</div>
                </TabPanel>
            </Card>
        </div>
    );
}
