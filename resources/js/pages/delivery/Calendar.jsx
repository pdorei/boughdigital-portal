import React, { useState } from 'react';
import { CalendarDays } from 'lucide-react';
import { getCalendarClient } from '@/api/delivery';
import Select from '@/components/forms/Select';
import PageHeader from '@/components/layout/PageHeader';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import { useClientChoices } from '@/hooks/useClientChoices';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import CalendarManager from '@/pages/clients/components/content/calendar/CalendarManager';

/** The editorial calendar of one client, chosen here. The same calendar is on the client's Content tab. */
export default function Calendar({ base }) {
    const { workspaceName, workspaceSlug } = useWorkspace();
    const clients = useClientChoices();
    const [chosen, setChosen] = useState(() => new URLSearchParams(window.location.search).get('client') || '');
    const id = chosen || clients[0]?.value || '';
    const resource = useResource(() => (id ? getCalendarClient(workspaceSlug, id) : Promise.resolve({ data: null })), [id]);

    function choose(value) {
        setChosen(value);
        const url = new URL(window.location.href);
        url.searchParams.set('client', value);
        window.history.replaceState(null, '', url);
    }

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Editorial calendar" description="What each client is going to publish, and when." />
            {clients.length ? <div className="filter-bar"><Select label="Client" value={id} onChange={(event) => choose(event.target.value)} options={clients} /></div> : null}
            <Card padded>
                <Resource resource={resource} label="Loading calendar">
                    {(client) => (client ? <CalendarManager key={client.id} client={client} base={base} writers={client.writers} canCreateArticle={client.can_create_article} /> : <EmptyState icon={CalendarDays} title="No clients" copy="Clients you can access appear here." />)}
                </Resource>
            </Card>
        </div>
    );
}
