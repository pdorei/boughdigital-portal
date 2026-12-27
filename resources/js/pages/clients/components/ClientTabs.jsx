import { usePermissions } from '@/hooks/usePermissions';
import React, { useState } from 'react';
import Card from '@/components/ui/Card';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import ActivityFeed from '@/pages/activity/components/ActivityFeed';
import ClientAiConfigPanel from '@/pages/clients/components/ai-config/ClientAiConfigPanel';
import ClientOverview from '@/pages/clients/components/ClientOverview';
import WebsiteAudit from '@/pages/clients/components/audits/WebsiteAudit';
import CompetitorManager from '@/pages/clients/components/competitors/CompetitorManager';
import ContentSection from '@/pages/clients/components/content/ContentSection';
import IntegrationManager from '@/pages/clients/components/integrations/IntegrationManager';
import ClientProfile from '@/pages/clients/components/profile/ClientProfile';
import DocumentChecklist from '@/pages/clients/components/profile/DocumentChecklist';
import ReportBuilder from '@/pages/clients/components/reports/ReportBuilder';
import DocumentManager from '@/pages/documents/components/DocumentManager';
import TaskManager from '@/pages/tasks/components/TaskManager';
import { tabFromUrl, writeTabToUrl } from '@/utils/tabs';

const TABS = ['Overview', 'Profile', 'Integrations', 'Documents', 'Tasks', 'Content', 'Competitors', 'Website audit', 'Reports', 'AI Configuration', 'Activity'];

export default function ClientTabs({ client, team, base, formOptions, writers, can = {} }) {
    const { can: allowed } = usePermissions();
    const access = { Integrations: 'operations.integrations.view', Documents: 'operations.documents.view', Tasks: 'operations.tasks.view', Competitors: 'operations.competitors.view', 'Website audit': 'reporting.performance.view', Reports: 'reporting.performance.view', 'AI Configuration': 'operations.ai_config.view', Activity: 'operations.client_activity.view' };
    const profileKeys = ['workspace.clients.update', 'delivery.workflow.manage', 'commercial.terms.view', 'commercial.offers.view', 'commercial.access.view'];
    const tabs = TABS.filter(tab => tab === 'Overview' || (tab === 'Profile' && profileKeys.some(allowed)) || (tab === 'Content'
        ? ['delivery.articles.view','delivery.calendar.view','delivery.pillars.view'].some(allowed)
        : Boolean(access[tab]) && allowed(access[tab])));
    const [documentsVersion, setDocumentsVersion] = useState(0);
    // The document list starts again when the checklist added a document to it.
    const [savedDrafts, setSavedDrafts] = useState(0);
    const [activeTab, setActiveTab] = useState(() => tabFromUrl('tab', tabs, 'Overview'));
    const clientOption = [{ value: client.id, label: client.name }];

    return (
        <Card>
            <Tabs
                tabs={tabs}
                activeTab={activeTab}
                onChange={(tab) => {
                    setActiveTab(tab);
                    writeTabToUrl('tab', tab);
                }}
            />
            <TabPanel tab={activeTab}>
                {activeTab === 'Overview' ? <ClientOverview client={client} team={team} base={base} formOptions={formOptions} /> : null}
                {activeTab === 'Profile' ? <div className="card-pad"><ClientProfile client={client} /></div> : null}
                {activeTab === 'Integrations' ? (
                    <div className="card-pad">
                        <IntegrationManager client={client} />
                    </div>
                ) : null}
                {activeTab === 'Tasks' ? (
                    <div className="card-pad">
                        <TaskManager base={base} formOptions={{ ...formOptions, clients: clientOption }} fixedFilters={{ client_id: client.id }} showClient={false} />
                    </div>
                ) : null}
                {activeTab === 'Documents' ? (
                    <div className="card-pad page-stack">
                        <DocumentManager key={savedDrafts} base={base} clients={clientOption} clientId={client.id} folders={client.folders} onChanged={() => setDocumentsVersion((version) => version + 1)} />
                        <DocumentChecklist client={client} version={documentsVersion} onSaved={() => setSavedDrafts((count) => count + 1)} />
                    </div>
                ) : null}
                {activeTab === 'Content' ? (
                    <div className="card-pad">
                        <ContentSection client={client} base={base} writers={writers} canCreateArticle={Boolean(can.create_article)} />
                    </div>
                ) : null}
                {activeTab === 'Competitors' ? (
                    <div className="card-pad">
                        <CompetitorManager client={client} />
                    </div>
                ) : null}
                {activeTab === 'Website audit' ? <div className="card-pad"><WebsiteAudit client={client} assignees={formOptions.assignees} /></div> : null}
                {activeTab === 'Reports' ? <div className="card-pad"><ReportBuilder client={client} /></div> : null}
                {activeTab === 'AI Configuration' ? (
                    <div className="card-pad">
                        <ClientAiConfigPanel client={client} />
                    </div>
                ) : null}
                {activeTab === 'Activity' ? <ActivityFeed base={base} clientId={client.id} /> : null}
            </TabPanel>
        </Card>
    );
}
