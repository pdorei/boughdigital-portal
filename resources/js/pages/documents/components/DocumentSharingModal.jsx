import React from 'react';
import { classifyDocument, getChecklist } from '@/api/clientProfile';
import FormModal from '@/components/forms/FormModal';
import LoadingState from '@/components/ui/LoadingState';
import Modal from '@/components/ui/Modal';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

export default function DocumentSharingModal({ document, onClose, onSaved }) {
    const { workspaceSlug } = useWorkspace();
    const { data: types, error } = useResource(() => getChecklist(workspaceSlug, document.client_id));

    if (!types) return <Modal title="Type and sharing" onClose={onClose}>{error ? <p className="muted">{error}</p> : <LoadingState label="Loading document types" />}</Modal>;

    return (
        <FormModal
            title="Type and sharing"
            description={document.title}
            fields={[
                { name: 'document_type_id', label: 'Document type', type: 'select', value: document.document_type_id, options: [{ value: '', label: 'Not on the checklist' }, ...types.map((type) => ({ value: type.id, label: type.name }))] },
                { name: 'visible_to_client', label: 'Show in the client portal, under Reports', type: 'checkbox', value: document.visible_to_client },
            ]}
            onClose={onClose}
            onSubmit={async (values) => {
                const response = await classifyDocument(workspaceSlug, document.client_id, document.id, values);
                onSaved(document, response.data.release_waiting ? 'Saved. The client sees it once their Team Leader releases it.' : 'Document updated.');
            }}
        />
    );
}
