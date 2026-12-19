import React, { useEffect, useRef, useState } from 'react';
import { X } from 'lucide-react';
import IconButton from '@/components/ui/IconButton';
import { BrandLockup } from '@/components/layout/Brand';
import { usePermissions } from '@/hooks/usePermissions';
import { useNavBadges } from '@/hooks/useNavBadges';
import { useWorkspace } from '@/hooks/useWorkspace';

export default function Sidebar({ nav, base, workspace, section, onClose }) {
    const { page } = useWorkspace();
    const { can } = usePermissions();
    const navBadges = useNavBadges(section === 'admin' && can('upwork.manage'));
    const bumps = useBadgeBumps(navBadges);

    return (
        <aside className="sidebar">
            <div className="sidebar-head">
                <BrandLockup workspace={workspace} section={section} />
                <IconButton icon={X} label="Close navigation" onClick={onClose} />
            </div>
            <nav className="nav-list" aria-label="Main">
                {nav.filter((item) => !item.ability || can(item.ability)).map(({ type, slug, active, label, icon: Icon, badge }) => {
                    if (type === 'section') {
                        return <div key={`section-${label}`} className="nav-section-label">{label}</div>;
                    }

                    const isActive = (active || [slug]).includes(page);
                    // Counts come from the server (/admin/api/nav-badges), never computed here.
                    const count = badge ? Number(navBadges?.[badge] || 0) : 0;

                    return (
                        <a key={slug} className={`nav-link${isActive ? ' is-active' : ''}`} href={`${base}/${slug}`} aria-current={isActive ? 'page' : undefined}>
                            <Icon size={18} aria-hidden="true" />
                            <span>{label}</span>
                            {count > 0 ? (
                                <span key={bumps[badge] || 0} className={`nav-badge${bumps[badge] ? ' is-bumped' : ''}`} aria-label={`${count} waiting`}>{count > 99 ? '99+' : count}</span>
                            ) : null}
                        </a>
                    );
                })}
            </nav>
        </aside>
    );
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
