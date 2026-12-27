import React, { useCallback, useEffect, useId, useRef, useState } from 'react';
import { Bell } from 'lucide-react';
import { getNotifications, readNotifications } from '@/api/inbox';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useLive } from '@/hooks/useLive';
import { useMountTransition } from '@/hooks/useMountTransition';
import { useWorkspace } from '@/hooks/useWorkspace';

const REFRESH_MS = 60000;

/** Unread notifications of this workspace. Updated live, and each minute while the tab is visible. */
export default function NotificationBell({ base }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const panelId = useId();
    const rootRef = useRef(null);
    const triggerRef = useRef(null);
    const [open, setOpen] = useState(false);
    const panel = useMountTransition(open);
    const [state, setState] = useState({ rows: [], unread: 0, failed: false });

    const show = (response) => setState({ rows: response.data, unread: response.unread, failed: false });
    const load = useCallback(() => getNotifications(workspaceSlug).then(show).catch(() => setState((current) => ({ ...current, failed: true }))), [workspaceSlug]);

    useLive('me', load);

    useEffect(() => {
        load();
        const timer = window.setInterval(() => document.visibilityState === 'visible' && load(), REFRESH_MS);

        return () => window.clearInterval(timer);
    }, [load]);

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

    async function openNotification(event, row) {
        if (!row.path || row.read || event.metaKey || event.ctrlKey) return;
        event.preventDefault();
        // The page still opens when marking it as read fails.
        await readNotifications(workspaceSlug, row.id).catch(() => {});
        window.location.assign(row.path);
    }

    return (
        <div ref={rootRef} className="user-menu">
            <button ref={triggerRef} className="icon-btn notification-trigger" type="button" aria-label={state.unread ? `Notifications, ${state.unread} unread` : 'Notifications'} aria-expanded={open} aria-controls={panelId} onClick={() => setOpen(!open)}>
                <Bell size={18} aria-hidden="true" />
                {state.unread ? <span className="notification-count" aria-hidden="true">{state.unread > 99 ? '99+' : state.unread}</span> : null}
            </button>
            {panel.mounted ? (
                <div id={panelId} className="user-menu-panel notification-panel" data-motion={panel.motion}>
                    <div className="notification-head">
                        <strong>Notifications</strong>
                        {state.unread ? <button className="link link-button" type="button" onClick={() => readNotifications(workspaceSlug).then(show).catch(() => {})}>Mark all as read</button> : null}
                    </div>
                    {state.failed ? <p className="notification-empty">Notifications could not be loaded.</p> : null}
                    {!state.failed && !state.rows.length ? <p className="notification-empty">Nothing yet.</p> : null}
                    <ul>
                        {state.rows.map((row) => (
                            <li key={row.id}>
                                <a className={row.read ? undefined : 'is-unread'} href={row.path || `${base}/dashboard`} onClick={(event) => openNotification(event, row)}>
                                    <span>{row.text}</span>
                                    <small>{formatDateTime(row.at)}{row.read ? '' : ' · Unread'}</small>
                                </a>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
        </div>
    );
}
