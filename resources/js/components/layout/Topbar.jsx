import React from 'react';
import { Menu } from 'lucide-react';
import Breadcrumbs from '@/components/layout/Breadcrumbs';
import NotificationBell from '@/components/layout/NotificationBell';
import WorkspaceSwitcher from './WorkspaceSwitcher';
import UserMenu from '@/components/layout/UserMenu';
import IconButton from '@/components/ui/IconButton';

export default function Topbar({ title, workspace, section, base, onMenu }) {
    return (
        <header className="topbar">
            <div className="topbar-lead">
                <div className="mobile-only">
                    <IconButton icon={Menu} label="Open navigation" onClick={onMenu} />
                </div>
                <Breadcrumbs section={section} workspaceName={workspace?.name} base={base} title={title} />
            </div>
            <div className="top-actions">
                {workspace && <WorkspaceSwitcher />}
                {workspace && section !== 'admin' ? <NotificationBell base={base} /> : null}
                <UserMenu workspace={workspace} base={base} showProfile={section !== 'portal'} />
            </div>
        </header>
    );
}
