import { useEffect, useLayoutEffect, useState } from 'react';
import { MOTION } from '@/utils/motion';

/**
 * Keeps something rendered while it animates out.
 *
 *   const { mounted, motion } = useMountTransition(open);
 *   mounted ? <div data-motion={motion}>…</div> : null
 *
 * motion is "enter" while shown and "exit" while leaving; app.css animates
 * [data-motion] elements. The element unmounts after `duration` (a timer, so
 * it never gets stuck when an animation does not run).
 */
export function useMountTransition(open, duration = MOTION.fast) {
    const [mounted, setMounted] = useState(open);

    useEffect(() => {
        if (open) {
            setMounted(true);
            return undefined;
        }

        const timer = window.setTimeout(() => setMounted(false), duration + 20);

        return () => window.clearTimeout(timer);
    }, [open, duration]);

    return { mounted: open || mounted, motion: open ? 'enter' : 'exit' };
}

/**
 * Exit animation for overlays that the parent unmounts directly
 * ({open ? <Modal /> : null}). When the component unmounts, a non-interactive
 * copy of its root (aria-hidden, inert, no ids) is left in <body> with the
 * "is-leaving" class and removed when its CSS exit animation ends. Focus
 * handling and Escape are unaffected: the real component is already gone.
 */
export function useExitGhost(ref, duration = MOTION.fast) {
    useLayoutEffect(() => {
        const node = ref.current;

        return () => {
            if (!node?.isConnected || window.matchMedia?.('print').matches) return;

            const ghost = node.cloneNode(true);
            ghost.classList.add('is-leaving');
            ghost.setAttribute('aria-hidden', 'true');
            ghost.inert = true;
            ghost.removeAttribute('id');
            ghost.querySelectorAll('[id]').forEach((element) => element.removeAttribute('id'));
            document.body.appendChild(ghost);

            const remove = () => ghost.remove();
            ghost.addEventListener('animationend', (event) => event.target === ghost && remove());
            window.setTimeout(remove, duration + 80);
        };
    }, [ref, duration]);
}
