import React, { useEffect, useId, useMemo, useRef, useState } from 'react';
import { ChevronDown, KeyRound, LogOut, ShieldCheck, User } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import { useMountTransition } from '@/hooks/useMountTransition';
import { useWorkspace } from '@/hooks/useWorkspace';
import { optionLabel } from '@/utils/options';

function csrfInput(csrf) {
    return <input type="hidden" name="_token" value={csrf} />;
}

export default function UserMenu({ workspace, base, showProfile = true }) {
    const { csrf, user } = useAuth();
    const { options } = useWorkspace();
    const initials = useMemo(() => (user?.name || 'User').split(' ').map((part) => part[0]).join('').slice(0, 2), [user?.name]);
    const panelId = useId();
    const rootRef = useRef(null);
    const triggerRef = useRef(null);
    const [open, setOpen] = useState(false);
    const panel = useMountTransition(open);

    useEffect(() => {
        if (!open) return undefined;

        const closeFromOutside = (event) => !rootRef.current?.contains(event.target) && setOpen(false);
        const closeOnEscape = (event) => {
            if (event.key !== 'Escape') return;
            setOpen(false);
            triggerRef.current?.focus();
        };
        document.addEventListener('mousedown', closeFromOutside);
        document.addEventListener('focusin', closeFromOutside);
        document.addEventListener('keydown', closeOnEscape);

        return () => {
            document.removeEventListener('mousedown', closeFromOutside);
            document.removeEventListener('focusin', closeFromOutside);
            document.removeEventListener('keydown', closeOnEscape);
        };
    }, [open]);

    return (
        <div ref={rootRef} className="user-menu">
            <button ref={triggerRef} className="btn btn-secondary" type="button" aria-label={`Account menu, ${user?.name || 'User'}`} aria-expanded={open} aria-controls={panelId} onClick={() => setOpen(!open)}>
                <span className="avatar">
                    {user?.avatar_url ? <img src={user.avatar_url} alt="" /> : initials}
                </span>
                <span className="user-menu-name">{user?.name || 'User'}</span>
                <ChevronDown className="user-menu-chevron" size={16} aria-hidden="true" />
            </button>
            {panel.mounted ? (
                <div id={panelId} className="user-menu-panel" data-motion={panel.motion}>
                    <div className="user-card">
                        <div className="font-bold">{user?.name}</div>
                        <div className="muted truncate">{user?.email}</div>
                        <div className="muted mt-1 text-xs">{optionLabel(options.roles, user?.role)} / {workspace?.name || 'Platform'}</div>
                    </div>
                    <div className="p-2">
                        {showProfile ? (
                            <>
                                <a className="menu-link" href={`${base}/profile`}><User size={17} />Profile</a>
                                <a className="menu-link" href={`${base}/profile#password`}><KeyRound size={17} />Change Password</a>
                            </>
                        ) : null}
                        <a className="menu-link" href="/two-factor"><ShieldCheck size={17} />Two-factor sign-in</a>
                        <form method="post" action="/logout">
                            {csrfInput(csrf)}
                            <button className="menu-button" type="submit"><LogOut size={17} />Logout</button>
                        </form>
                    </div>
                </div>
            ) : null}
        </div>
    );
}
