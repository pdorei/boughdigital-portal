/**
 * Motion timings in milliseconds. They mirror the CSS tokens in app.css
 * (--motion-fast / --motion-base / --motion-dialog / --motion-slow); keep the two in step.
 */
export const MOTION = {
    fast: 120,
    base: 180,
    dialog: 220,
    slow: 260,
};

export function prefersReducedMotion() {
    return typeof window !== 'undefined'
        && typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

const INTRO_WINDOW_MS = 2000;
const introDecisions = new Map();

/**
 * Whether the one-off intro (dashboard card stagger and count-up) plays on
 * this page. It plays once per browser session per page: the first visit
 * stores a sessionStorage key, later visits, refreshed data, re-mounts and a
 * tab regaining focus never replay it. Reduced motion never plays it.
 */
export function introPlays(scope = window.location.pathname) {
    if (!introDecisions.has(scope)) {
        let play = false;

        if (!prefersReducedMotion()) {
            try {
                const key = `bough:intro:${scope}`;

                if (!window.sessionStorage.getItem(key)) {
                    window.sessionStorage.setItem(key, '1');
                    play = true;
                }
            } catch {
                play = false;
            }
        }

        introDecisions.set(scope, { play, at: performance.now() });
    }

    const decision = introDecisions.get(scope);

    // Cards that mount long after the page loaded (data reloaded, a panel
    // re-opened) appear without the intro.
    return decision.play && performance.now() - decision.at < INTRO_WINDOW_MS;
}
