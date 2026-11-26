import { useState, useEffect, useRef } from '@wordpress/element';

import { formatNumber, prefersReducedMotion } from './utils';

const CountUp = ({ value, format = formatNumber }) => {
    const [shown, setShown] = useState(prefersReducedMotion() ? value : 0);
    const fromRef = useRef(shown);

    useEffect(() => {
        const from = fromRef.current;
        if (prefersReducedMotion() || from === value) {
            fromRef.current = value;
            setShown(value);
            return undefined;
        }

        let frame;
        let start = null;
        const tick = (time) => {
            if (null === start) {
                start = time;
            }
            const progress = 1 - Math.pow(1 - Math.min(1, (time - start) / 800), 4);
            const current = from + (value - from) * progress;
            fromRef.current = current;
            setShown(current);
            if (progress < 1) {
                frame = window.requestAnimationFrame(tick);
            }
        };
        frame = window.requestAnimationFrame(tick);

        return () => window.cancelAnimationFrame(frame);
    }, [value]);

    return format(shown);
};

export default CountUp;
