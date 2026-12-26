import { useEffect } from 'react';

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';

// Open overlays, last one on top. Only the top one reacts to Escape and Tab.
const stack = [];
let restoreBody = null;

function lockScroll() {
    if (restoreBody) return;

    const { overflow, paddingRight } = document.body.style;
    const scrollbar = window.innerWidth - document.documentElement.clientWidth;
    document.body.style.overflow = 'hidden';
    if (scrollbar > 0) document.body.style.paddingRight = `${scrollbar}px`;
    restoreBody = () => Object.assign(document.body.style, { overflow, paddingRight });
}

function unlockScroll() {
    restoreBody?.();
    restoreBody = null;
}

/**
 * Behaviour shared by Modal, Drawer and the mobile navigation: moves focus in
 * and returns it on close, keeps Tab inside, closes the top overlay on Escape
 * and stops the page behind from scrolling. `closeRef.current` is null while
 * the overlay may not be closed.
 */
export function useOverlay(ref, closeRef, initialFocus = null) {
    useEffect(() => {
        const previouslyFocused = document.activeElement;
        const token = {};
        stack.push(token);
        lockScroll();
        const target = initialFocus && [...ref.current.querySelectorAll(initialFocus)].find((element) => !element.disabled);
        (target || ref.current)?.focus({ preventScroll: true });

        function handleKeyDown(event) {
            if (stack[stack.length - 1] !== token) return;

            if (event.key === 'Escape') {
                closeRef.current?.();
                return;
            }

            if (event.key !== 'Tab' || !ref.current?.contains(document.activeElement)) return;

            const items = [...ref.current.querySelectorAll(FOCUSABLE)].filter((element) => element.getClientRects().length);
            const first = items[0];
            const last = items[items.length - 1];
            const atStart = document.activeElement === first || document.activeElement === ref.current;

            if (!first) {
                event.preventDefault();
            } else if (event.shiftKey && atStart) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }

        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.removeEventListener('keydown', handleKeyDown);
            stack.splice(stack.indexOf(token), 1);
            if (!stack.length) unlockScroll();
            previouslyFocused?.focus?.({ preventScroll: true });
        };
    }, []);
}
