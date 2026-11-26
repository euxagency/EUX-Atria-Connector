import { useState, useEffect } from '@wordpress/element';

/**
 * The value, but only after it has stopped changing for `delay` ms.
 * Used so typing in a search doesn't send a request on every key.
 *
 * @param {*}      value  The live value, e.g. what has been typed.
 * @param {number} delay  Wait in ms after the last change.
 * @return {*} The value as it was when typing stopped.
 */
const useDebouncedValue = (value, delay) => {
    const [settled, setSettled] = useState(value);

    useEffect(() => {
        const timer = setTimeout(() => setSettled(value), delay);
        return () => clearTimeout(timer);
    }, [value, delay]);

    return settled;
};

export default useDebouncedValue;
