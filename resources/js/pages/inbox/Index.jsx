import React, { useState } from 'react';
import PageHeader from '@/components/layout/PageHeader';
import Card from '@/components/ui/Card';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import { usePermissions } from '@/hooks/usePermissions';
import { useUrlTab } from '@/hooks/useUrlTab';
import { useWorkspace } from '@/hooks/useWorkspace';
import MessageList from '@/pages/inbox/components/MessageList';
import Outbox from '@/pages/inbox/components/Outbox';
import WaitingEmails from '@/pages/inbox/components/WaitingEmails';

export default function InboxPage({ base, action = null }) {
    const { can } = usePermissions();
    const { workspaceName } = useWorkspace();
    const tabs = [can('inbox.messages.view') && 'Inbox', can('inbox.outbox.view') && 'Outbox'].filter(Boolean);
    const [tab, setTab] = useUrlTab(tabs);
    const [waiting, setWaiting] = useState(0);
    // Counts up when an email changes in one of the two lists, so the other one loads again.
    const [stamp, setStamp] = useState(0);

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Inbox" description="Messages to answer, and emails waiting for the client's Team Leader to approve." action={action} />
            {can('inbox.outbox.view') ? <WaitingEmails base={base} onCount={setWaiting} stamp={stamp} onSeeAll={() => setTab('Outbox')} hidden={tab === 'Outbox'} /> : null}
            <Card>
                <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Inbox sections" counts={{ Outbox: waiting }} />
                <TabPanel tab={tab}><div className="card-pad">{tab === 'Outbox' ? <Outbox base={base} onChanged={() => setStamp((current) => current + 1)} /> : <MessageList base={base} />}</div></TabPanel>
            </Card>
        </div>
    );
}
