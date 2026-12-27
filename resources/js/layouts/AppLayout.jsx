import React, { useEffect, useRef, useState } from 'react';
import Sidebar from '@/components/layout/Sidebar';
import Topbar from '@/components/layout/Topbar';
import TwoFactorReminder from '@/components/layout/TwoFactorReminder';
import Toast from '@/components/ui/Toast';
import { useMountTransition } from '@/hooks/useMountTransition';
import { useOverlay } from '@/hooks/useOverlay';
import { consumeFlash } from '@/utils/flash';
import { MOTION } from '@/utils/motion';

const DESKTOP = '(min-width: 1024px)';

function MobileNavigation({ motion, onClose, children }) {
    const panelRef = useRef(null);
    const closeRef = useRef(onClose);
    closeRef.current = onClose;

    useOverlay(panelRef, closeRef);

    // Rotating or widening to the desktop layout must not leave the page locked behind a hidden panel.
    useEffect(() => {
        const desktop = window.matchMedia(DESKTOP);
        const close = () => desktop.matches && closeRef.current();
        desktop.addEventListener('change', close);

        return () => desktop.removeEventListener('change', close);
    }, []);

    return (
        <div className="mobile-sidebar" data-motion={motion}>
            <div ref={panelRef} className="mobile-sidebar-panel" role="dialog" aria-modal="true" aria-label="Navigation" tabIndex={-1}>{children}</div>
            <button className="mobile-scrim" type="button" tabIndex={-1} onClick={onClose} aria-label="Close navigation" />
        </div>
    );
}

export default function AppLayout({ nav, base, workspace, section, title, children }) {
    const [mobileOpen, setMobileOpen] = useState(false);
    const mobileNav = useMountTransition(mobileOpen, MOTION.base);
    const [flashMessage] = useState(consumeFlash);
    const sidebar = { nav, base, workspace, section };

    return (
        <div className="app-root app-shell">
            <div className="hidden lg:block">
                <Sidebar {...sidebar} />
            </div>
            {mobileNav.mounted ? (
                <MobileNavigation motion={mobileNav.motion} onClose={() => setMobileOpen(false)}>
                    <Sidebar {...sidebar} onClose={() => setMobileOpen(false)} />
                </MobileNavigation>
            ) : null}
            <div className="main-pane">
                <Topbar title={title} workspace={workspace} section={section} base={base} onMenu={() => setMobileOpen(true)} />
                <main className="content-wrap">
                    <Toast message={flashMessage} stamp={flashMessage || ''} />
                    <TwoFactorReminder />
                    {children}
                </main>
            </div>
        </div>
    );
}
