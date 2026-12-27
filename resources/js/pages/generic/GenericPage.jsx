import React from 'react';
import { SearchX } from 'lucide-react';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import PageHeader from '@/components/layout/PageHeader';
import { useWorkspace } from '@/hooks/useWorkspace';

export default function GenericPage({ title }) {
    const { workspaceName } = useWorkspace();

    return (
        <div className="page-stack">
            <PageHeader eyebrow={workspaceName || 'Bough Digital'} title={title} />
            <Card>
                <EmptyState icon={SearchX} title="This page does not exist" copy="Use the menu to go on." />
            </Card>
        </div>
    );
}
