import React from 'react';
import { Building2 } from 'lucide-react';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import { useAuth } from '@/hooks/useAuth';
import { useWorkspace } from '@/hooks/useWorkspace';
import MinimalLayout from '@/layouts/MinimalLayout';

/** Shown to active members whose role has no enabled features yet. */
export default function WorkspaceLanding() {
    const { user } = useAuth();
    const { workspace } = useWorkspace();
    const role = user.memberships.find((item) => item.id === workspace.id)?.role;

    return (
        <MinimalLayout title="Dashboard">
            <Card>
                <EmptyState icon={Building2} title="No features available yet" copy={`Your role in this workspace is ${role}. Nothing is enabled for it at the moment.`} />
            </Card>
        </MinimalLayout>
    );
}
