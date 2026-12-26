import React, { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { EllipsisVertical } from 'lucide-react';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import { useMountTransition } from '@/hooks/useMountTransition';

const MENU_WIDTH = 210;
const EDGE = 12;

function actionKey(action, index) {
    return action.key || action.label || String(index);
}

export default function RowActions({ actions = [], label = 'Open actions' }) {
    const id = useId();
    const triggerRef = useRef(null);
    const menuRef = useRef(null);
    const [open, setOpen] = useState(false);
    const [position, setPosition] = useState({ top: 0, left: 0, origin: 'top right' });
    const menu = useMountTransition(open);
    const [confirmAction, setConfirmAction] = useState(null);
    const [loading, setLoading] = useState(false);
    const visibleActions = actions.filter(Boolean);

    useEffect(() => {
        function closeOtherMenus(event) {
            if (event.detail !== id) setOpen(false);
        }

        function closeFromOutside(event) {
            if (!open) return;
            if (triggerRef.current?.contains(event.target) || menuRef.current?.contains(event.target)) return;
            setOpen(false);
        }

        // The menu is fixed to the viewport, so it cannot follow its row.
        function closeOnMove(event) {
            if (open && !menuRef.current?.contains(event.target)) setOpen(false);
        }

        window.addEventListener('row-actions:open', closeOtherMenus);
        document.addEventListener('mousedown', closeFromOutside);
        window.addEventListener('scroll', closeOnMove, true);
        window.addEventListener('resize', closeOnMove);

        return () => {
            window.removeEventListener('row-actions:open', closeOtherMenus);
            document.removeEventListener('mousedown', closeFromOutside);
            window.removeEventListener('scroll', closeOnMove, true);
            window.removeEventListener('resize', closeOnMove);
        };
    }, [id, open]);

    useLayoutEffect(() => {
        if (!open || !triggerRef.current || !menuRef.current) return;

        const rect = triggerRef.current.getBoundingClientRect();
        const height = menuRef.current.offsetHeight;
        const below = rect.bottom + 6;
        const top = below + height <= window.innerHeight - EDGE ? below : Math.max(EDGE, rect.top - height - 6);
        setPosition({
            top,
            left: Math.max(EDGE, Math.min(rect.right - MENU_WIDTH, window.innerWidth - MENU_WIDTH - EDGE)),
            // Grow out of the corner nearest the trigger.
            origin: top < rect.bottom ? 'bottom right' : 'top right',
        });
        menuRef.current.querySelector('[role="menuitem"]')?.focus({ preventScroll: true });
    }, [open]);

    function close() {
        setOpen(false);
        triggerRef.current?.focus({ preventScroll: true });
    }

    function toggle() {
        const next = !open;

        setOpen(next);
        if (next) {
            window.dispatchEvent(new CustomEvent('row-actions:open', { detail: id }));
        }
    }

    async function runAction(action) {
        // Back to the trigger first, so a dialog returns focus there when it closes.
        close();

        if (action.confirm) {
            setConfirmAction(action);
            return;
        }

        await action.onClick?.();
    }

    async function confirm() {
        if (!confirmAction) return;

        setLoading(true);
        try {
            await confirmAction.onClick?.();
            setConfirmAction(null);
        } finally {
            setLoading(false);
        }
    }

    function focusMenuItem(direction) {
        const items = Array.from(menuRef.current?.querySelectorAll('[role="menuitem"]') || []);
        if (!items.length) return;

        const activeIndex = items.indexOf(document.activeElement);
        const nextIndex = activeIndex === -1
            ? 0
            : (activeIndex + direction + items.length) % items.length;

        items[nextIndex].focus();
    }

    function handleMenuKeyDown(event) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            focusMenuItem(1);
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            focusMenuItem(-1);
        }

        if (event.key === 'Escape') {
            event.stopPropagation();
            close();
        }

        if (event.key === 'Tab') close();
    }

    if (!visibleActions.length) {
        return null;
    }

    const normalActions = visibleActions.filter((action) => action.variant !== 'danger');
    const dangerActions = visibleActions.filter((action) => action.variant === 'danger');
    const orderedActions = [...normalActions, ...dangerActions];

    return (
        <>
            <div className="row-actions">
                <button
                    ref={triggerRef}
                    type="button"
                    className="row-actions-trigger"
                    aria-label={label}
                    aria-expanded={open}
                    aria-haspopup="menu"
                    title="Actions"
                    onClick={toggle}
                    onKeyDown={(event) => {
                        if (event.key === 'ArrowDown') {
                            event.preventDefault();
                            if (!open) toggle();
                        }
                    }}
                >
                    <EllipsisVertical size={18} />
                </button>
                {menu.mounted ? createPortal(
                    <div
                        ref={menuRef}
                        className="row-actions-menu"
                        role="menu"
                        data-motion={menu.motion}
                        style={{ top: position.top, left: position.left, transformOrigin: position.origin }}
                        onKeyDown={handleMenuKeyDown}
                    >
                        {orderedActions.map((action, index) => {
                            const Icon = action.icon;
                            const separated = index > 0 && action.variant === 'danger' && orderedActions[index - 1]?.variant !== 'danger';
                            const className = `row-actions-item${action.variant === 'danger' ? ' row-actions-item-danger' : ''}${separated ? ' row-actions-item-separated' : ''}`;

                            if (action.href) {
                                return (
                                    <a
                                        key={actionKey(action, index)}
                                        className={className}
                                        href={action.href}
                                        role="menuitem"
                                        onClick={() => setOpen(false)}
                                        {...(action.external ? { target: '_blank', rel: 'noopener noreferrer' } : {})}
                                    >
                                        {Icon ? <Icon size={16} /> : null}
                                        <span>{action.label}</span>
                                    </a>
                                );
                            }

                            return (
                                <button key={actionKey(action, index)} className={className} type="button" role="menuitem" onClick={() => runAction(action)}>
                                    {Icon ? <Icon size={16} /> : null}
                                    <span>{action.label}</span>
                                </button>
                            );
                        })}
                    </div>,
                    document.body,
                ) : null}
            </div>
            {confirmAction ? (
                <ConfirmDialog
                    title={confirmAction.confirm.title}
                    description={confirmAction.confirm.description}
                    confirmLabel={confirmAction.confirm.confirmLabel || confirmAction.label}
                    cancelLabel={confirmAction.confirm.cancelLabel}
                    variant={confirmAction.variant === 'danger' ? 'danger' : 'primary'}
                    loading={loading}
                    onCancel={() => setConfirmAction(null)}
                    onConfirm={confirm}
                />
            ) : null}
        </>
    );
}
