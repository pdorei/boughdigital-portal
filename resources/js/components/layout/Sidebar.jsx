import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { X } from 'lucide-react';
import IconButton from '@/components/ui/IconButton';
import { BrandLockup } from '@/components/layout/Brand';
import { useAuth } from '@/hooks/useAuth';
import { usePermissions } from '@/hooks/usePermissions';
import { useChosenWorkspace } from '@/hooks/useChosenWorkspace';
import { useNavBadges } from '@/hooks/useNavBadges';
import { useWorkspace } from '@/hooks/useWorkspace';
import { TAB_CHANGED } from '@/utils/tabs';

export default function Sidebar({ nav, base, workspace, section, onClose = null }) {
    const navRef = useRef(null);
    const { page } = useWorkspace();
    const { can } = usePermissions();
    const { user } = useAuth();
    const onPlatform = section === 'admin';
    const ownBadges = useNavBadges(onPlatform ? can('upwork.manage') : section === 'workspace', section === 'workspace' ? workspace?.slug : null);
    // On platform pages the inbox count is the one of the chosen workspace, from that workspace itself.
    const chosen = useChosenWorkspace();
    const chosenBadges = useNavBadges(onPlatform && Boolean(chosen?.slug), chosen?.slug);
    const navBadges = onPlatform ? { ...ownBadges, inbox: chosenBadges?.inbox } : ownBadges;
    const tab = useCurrentTab();
    const bumps = useBadgeBumps(ownBadges);

    // The navigation scrolls on its own; start with the current page in view.
    useLayoutEffect(() => {
        const list = navRef.current;
        const current = list?.querySelector('[aria-current="page"]');
        if (current && current.offsetTop + current.offsetHeight > list.clientHeight) {
            list.scrollTop = current.offsetTop - list.clientHeight / 2;
        }
    }, []);

    return (
        <aside className="sidebar">
            <div className="sidebar-head">
                <BrandLockup workspace={workspace} section={section} />
                {onClose ? <IconButton icon={X} label="Close navigation" onClick={onClose} /> : null}
            </div>
            <nav ref={navRef} className="nav-list" aria-label="Main">
                {visibleItems(nav, can, user?.role === 'super_admin').map(({ type, slug, tab: itemTab, first, exceptTabs, active, label, icon: Icon, badge }) => {
                    if (type === 'section') {
                        return <div key={`section-${label}`} className="nav-section-label">{label}</div>;
                    }

                    const isActive = (active || [slug]).includes(page) && (itemTab ? (tab ? itemTab === tab : first) : !exceptTabs?.includes(tab));
                    // Counts come from the server (nav-badges), never computed here.
                    const count = badge ? Number(navBadges?.[badge] || 0) : 0;

                    const place = onPlatform && badge === 'inbox' ? ` in ${chosen?.name}` : '';

                    return (
                        <a key={label} className={`nav-link${isActive ? ' is-active' : ''}`} href={`${base}/${slug}${itemTab ? `?tab=${itemTab}` : ''}`} aria-current={isActive ? 'page' : undefined}>
                            <Icon size={18} aria-hidden="true" />
                            <span>{label}</span>
                            {count > 0 ? (
                                <span key={bumps[badge] || 0} className={`nav-badge${bumps[badge] ? ' is-bumped' : ''}`} aria-label={`${count} waiting${place}`} title={place ? `${count} waiting${place}` : undefined}>{count > 99 ? '99+' : count}</span>
                            ) : null}
                        </a>
                    );
                })}
            </nav>
        </aside>
    );
}

/** The section in the address, for menu items that open one section of a page. */
function useCurrentTab() {
    const read = () => new URLSearchParams(window.location.search).get('tab');
    const [tab, setTab] = useState(read);

    useEffect(() => {
        const update = () => setTab(read());
        window.addEventListener(TAB_CHANGED, update);

        return () => window.removeEventListener(TAB_CHANGED, update);
    }, []);

    return tab;
}

/** Drops links the user cannot open, then section labels left without a link. */
function visibleItems(nav, can, isPlatform) {
    const allowed = nav.filter((item) => (!item.personal || !isPlatform) && (!item.ability || [item.ability].flat().some(can)));

    return allowed.filter((item, index) => item.type !== 'section' || (allowed[index + 1] && allowed[index + 1].type !== 'section'));
}

/**
 * Counts how often each badge changed after the first load. The badge is
 * keyed by that number, so a change replays its one-off "bump"; the first
 * load and unchanged polls never animate.
 */
function useBadgeBumps(navBadges) {
    const previous = useRef(null);
    const [bumps, setBumps] = useState({});

    useEffect(() => {
        if (!navBadges) return;

        const before = previous.current;
        previous.current = navBadges;
        if (!before) return;

        const changed = Object.keys(navBadges).filter((key) => Number(navBadges[key] || 0) !== Number(before[key] || 0));
        if (changed.length) {
            setBumps((current) => Object.fromEntries([
                ...Object.entries(current),
                ...changed.map((key) => [key, (current[key] || 0) + 1]),
            ]));
        }
    }, [navBadges]);

    return bumps;
}
