import React from 'react';
import { workspaceNav } from '@/constants/routes';
import { useAuth } from '@/hooks/useAuth';
import { useWorkspace } from '@/hooks/useWorkspace';
import AppLayout from '@/layouts/AppLayout';

export default function WorkspaceLayout({ title, children }) {
    const { user } = useAuth();
    const { workspace, workspaceSlug } = useWorkspace();

    return (
        <AppLayout nav={workspaceNav(user?.role)} base={`/${workspaceSlug}`} workspace={workspace} section="workspace" title={title}>
            {children}
        </AppLayout>
    );
}
