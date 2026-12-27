import React from 'react';
import { PORTAL_NAV_ITEMS } from '@/constants/routes';
import { useWorkspace } from '@/hooks/useWorkspace';
import AppLayout from '@/layouts/AppLayout';

/** The shell of Client accounts. */
export default function PortalLayout({ title, children }) {
    const { workspace, workspaceSlug } = useWorkspace();

    return (
        <AppLayout nav={PORTAL_NAV_ITEMS} base={`/${workspaceSlug}`} workspace={workspace} section="portal" title={title}>
            {children}
        </AppLayout>
    );
}
