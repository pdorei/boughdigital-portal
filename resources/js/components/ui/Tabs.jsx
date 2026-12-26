import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';

export default function Tabs({ tabs, activeTab, onChange, label = 'Sections' }) {
    const listRef = useRef(null);
    const indicatorRef = useRef(null);
    // The indicator jumps into place on first render and only slides afterwards.
    const [ready, setReady] = useState(false);

    // Keep the active tab visible when the row scrolls sideways (narrow screens,
    // or a page opened on a later tab). Only the tab row scrolls, not the page.
    useEffect(() => {
        const list = listRef.current;
        const active = list?.querySelector('.is-active');

        if (active && list.scrollWidth > list.clientWidth) {
            list.scrollLeft = active.offsetLeft - (list.clientWidth - active.clientWidth) / 2;
        }
    }, [activeTab]);

    // Position the sliding underline with transform only (no width/left
    // animation): translate to the tab, scale a 1px bar to its width.
    useLayoutEffect(() => {
        const list = listRef.current;
        const indicator = indicatorRef.current;
        if (!list || !indicator) return undefined;

        const place = () => {
            const active = list.querySelector('.is-active');
            indicator.style.opacity = active ? '1' : '0';
            if (active) {
                indicator.style.transform = `translateX(${active.offsetLeft}px) scaleX(${active.offsetWidth})`;
            }
        };

        place();
        const frame = window.requestAnimationFrame(() => setReady(true));
        const observer = typeof ResizeObserver === 'function' ? new ResizeObserver(place) : null;
        observer?.observe(list);

        return () => {
            window.cancelAnimationFrame(frame);
            observer?.disconnect();
        };
    }, [activeTab, tabs]);

    return (
        <div ref={listRef} className={`tabs has-indicator${ready ? ' is-ready' : ''}`} role="tablist" aria-label={label}>
            {tabs.map((tab) => (
                <button
                    key={tab}
                    className={`tab${activeTab === tab ? ' is-active' : ''}`}
                    type="button"
                    role="tab"
                    aria-selected={activeTab === tab}
                    onClick={() => onChange(tab)}
                >
                    {tab}
                </button>
            ))}
            <span ref={indicatorRef} className="tab-indicator" aria-hidden="true" />
        </div>
    );
}

/**
 * Wraps the content of the selected tab. Keyed by the tab, so switching tabs
 * fades the new panel in.
 */
export function TabPanel({ tab, children }) {
    return (
        <div key={tab} className="tab-panel" role="tabpanel" aria-label={tab}>
            {children}
        </div>
    );
}
