import React from 'react';
import WorkspaceAvatar from '@/components/ui/WorkspaceAvatar';

/** The Bough Digital product mark. Workspaces use WorkspaceAvatar. */
export function BrandMark() {
    return <span className="brand-mark" aria-hidden="true">B</span>;
}

export function BrandLockup({ workspace, section }) {
    return (
        <div className="brand-lockup">
            {workspace && section !== 'admin'
                ? <WorkspaceAvatar id={workspace.id} name={workspace.name} logoUrl={workspace.logo_url} size={42} />
                : <BrandMark />}
            <div className="min-w-0">
                <div className="brand-name">{section === 'admin' ? 'Bough Digital' : workspace?.name || 'Bough Digital'}</div>
                <div className="brand-subtitle">{section === 'admin' ? 'Platform admin' : 'Workspace portal'}</div>
            </div>
        </div>
    );
}
