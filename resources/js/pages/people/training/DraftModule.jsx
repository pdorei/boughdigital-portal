import React from 'react';
import { GraduationCap } from 'lucide-react';
import { draftModule } from '@/api/people';
import FormModal from '@/components/forms/FormModal';
import { useWorkspace } from '@/hooks/useWorkspace';

export const FORMATS = [{ value: 'document', label: 'Article' }, { value: 'slides', label: 'Slides' }, { value: 'video', label: 'Video' }];

export default function DraftModule({ onClose, onDrafted }) {
    const { workspaceSlug } = useWorkspace();

    return (
        <FormModal
            title="Draft a module"
            description="Claude writes the module and a quiz. It stays a draft until an Admin has checked it. A video is a set of slides that the portal reads aloud."
            fields={[
                { name: 'topic', label: 'Topic', icon: GraduationCap, required: true, maxLength: 300 },
                { name: 'format', label: 'Format', type: 'select', value: 'document', options: FORMATS },
            ]}
            submitLabel="Write draft"
            onClose={onClose}
            onSubmit={async (values) => onDrafted((await draftModule(workspaceSlug, values)).data)}
        />
    );
}
