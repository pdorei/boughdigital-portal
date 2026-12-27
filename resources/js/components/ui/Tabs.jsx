import React, { useLayoutEffect, useRef, useState } from 'react';

const NO_COUNTS = {};

/** `counts` shows a number behind a tab, by its name. Nothing is shown for zero. */
export default function Tabs({ tabs, activeTab, onChange, label = 'Sections', counts = NO_COUNTS }) {
    const listRef = useRef(null);
    const indicatorRef = useRef(null);
    // The indicator jumps into place on first render and only slides afterwards.
    const [ready, setReady] = useState(false);

    // Position the sliding underline with transform only (no width/left
    // animation): translate to the tab, scale a 1px bar to its width. The tabs
    // wrap onto more lines on a narrow screen, so its height moves too.
    useLayoutEffect(() => {
        const list = listRef.current;
        const indicator = indicatorRef.current;
        if (!list || !indicator) return undefined;

        const place = () => {
            const active = list.querySelector('.is-active');
            indicator.style.opacity = active ? '1' : '0';
            if (active) {
                indicator.style.transform = `translate(${active.offsetLeft}px, ${active.offsetTop + active.offsetHeight - 3}px) scaleX(${active.offsetWidth})`;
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
    }, [activeTab, tabs, counts]);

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
                    {tab}{counts[tab] ? <span className="tab-count">{counts[tab]}</span> : null}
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
