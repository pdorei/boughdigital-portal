import { useEffect, useState } from 'react';
import { MOTION } from '@/utils/motion';

const PLAIN_NUMBER = /^\d{1,3}(,\d{3})+$|^\d+$/;

/**
 * Counts a plain whole number (12 or 1,234) up from zero once, on mount, when
 * `play` is true. Anything else ($1,200, 4.2 GB, 85%) and every later value
 * is shown as is, so refreshed data never re-animates.
 */
export function useCountUp(value, play) {
    const text = value === null || value === undefined ? '' : String(value);
    const animatable = play && PLAIN_NUMBER.test(text);
    const [frameValue, setFrameValue] = useState(animatable ? 0 : null);

    useEffect(() => {
        if (!animatable) return undefined;

        const target = Number(text.replaceAll(',', ''));
        const duration = MOTION.slow + 40;
        const start = performance.now();
        let frame;

        const step = (now) => {
            const progress = Math.min(1, (now - start) / duration);
            const eased = 1 - (1 - progress) ** 3;

            if (progress < 1) {
                setFrameValue(Math.round(target * eased));
                frame = window.requestAnimationFrame(step);
            } else {
                setFrameValue(null);
            }
        };

        frame = window.requestAnimationFrame(step);

        return () => window.cancelAnimationFrame(frame);
        // Only the first value animates.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    if (frameValue === null) return value;

    return text.includes(',') ? frameValue.toLocaleString('en-AU') : String(frameValue);
}
