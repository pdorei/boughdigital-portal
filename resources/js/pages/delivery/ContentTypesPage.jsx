import React from 'react';
import PageHeader from '@/components/layout/PageHeader';
import { useWorkspace } from '@/hooks/useWorkspace';
import ContentTypes from '@/pages/settings/ContentTypes';

export default function ContentTypesPage() {
    const { workspaceName } = useWorkspace();

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName} title="Content types" description="What we make, and how each kind is briefed, written and checked." />
            <ContentTypes />
        </div>
    );
}
