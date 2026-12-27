import React, { useState } from 'react';
import Card from '@/components/ui/Card';
import PageHeader from '@/components/layout/PageHeader';
import { useWorkspace } from '@/hooks/useWorkspace';
import DocumentChecklist from '@/pages/clients/components/profile/DocumentChecklist';
import DocumentManager from '@/pages/documents/components/DocumentManager';

export default function DocumentsIndex({ base }) {
    const { pageData, workspaceName } = useWorkspace();
    const [clientId, setClientId] = useState(null);
    const [version, setVersion] = useState(0);
    const [stamp, setStamp] = useState(0);
    const clients = pageData.form_options?.clients || [];
    const client = clients.find((option) => String(option.value) === String(clientId));

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Documents" description="Uploaded client files and linked external documents. Uploaded files are private to people with access to the client." />
            <Card padded>
                <DocumentManager key={stamp} base={base} clients={clients} syncUrl onClient={setClientId} onChanged={() => setVersion((current) => current + 1)} />
            </Card>
            <Card padded>
                {client ? <DocumentChecklist client={{ id: client.value, name: client.label }} version={version} onSaved={() => setStamp((current) => current + 1)} /> : <p className="muted">Choose a client above to see which documents we have and which are missing.</p>}
            </Card>
        </div>
    );
}
