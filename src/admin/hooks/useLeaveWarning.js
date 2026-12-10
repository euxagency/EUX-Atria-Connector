import { useEffect } from '@wordpress/element';

/**
 * While active, ask before the tab is closed, refreshed or left (including the admin menu links):
 * the browser shows its own "Leave site?" popup. Browsers don't allow custom text in it.
 * Used while work runs from this tab (bulk sync, retrying the sync queue) that would stop if the page went.
 *
 * @param {boolean} active Whether to warn.
 */
const useLeaveWarning = (active) => {
    useEffect(() => {
        if (!active) {
            return undefined;
        }
        const warn = (event) => {
            event.preventDefault();
            event.returnValue = ''; // Older browsers need this to show the popup.
        };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [active]);
};

export default useLeaveWarning;
