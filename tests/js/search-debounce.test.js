/**
 * Typing in a search sends one request after typing stops, not one per key.
 * Renders a small component that "requests" the same way the tables do.
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { useEffect } from '@wordpress/element';

import useDebouncedValue from '../../src/admin/hooks/useDebouncedValue';
import { SEARCH_DEBOUNCE_MS } from '../../src/admin/components/Constants';

global.IS_REACT_ACT_ENVIRONMENT = true;

// Like SyncLog: the request runs only once the search has settled.
const Table = ({ search, page, onRequest }) => {
    const settled = useDebouncedValue(search, SEARCH_DEBOUNCE_MS);

    useEffect(() => {
        if (settled !== search) {
            return;
        }
        onRequest(`${settled}|${page}`);
    }, [settled, page]);

    return null;
};

let container;
let root;
const render = (props) => act(() => root.render(<Table {...props} />));
const wait = (ms) => act(() => jest.advanceTimersByTime(ms));

beforeEach(() => {
    jest.useFakeTimers();
    container = document.createElement('div');
    root = createRoot(container);
});

afterEach(() => {
    act(() => root.unmount());
    jest.useRealTimers();
});

test('typing "1234" quickly sends one request, after typing stops', () => {
    const onRequest = jest.fn();
    render({ search: '', page: 1, onRequest });
    expect(onRequest).toHaveBeenCalledTimes(1); // the first load

    for (const typed of ['1', '12', '123', '1234']) {
        render({ search: typed, page: 1, onRequest });
        wait(100); // the next key comes before the wait is up
    }
    expect(onRequest).toHaveBeenCalledTimes(1);

    wait(SEARCH_DEBOUNCE_MS);
    expect(onRequest).toHaveBeenCalledTimes(2);
    expect(onRequest).toHaveBeenLastCalledWith('1234|1');
});

test('a pause longer than the wait sends a request for what was typed so far', () => {
    const onRequest = jest.fn();
    render({ search: '', page: 1, onRequest });

    render({ search: '12', page: 1, onRequest });
    wait(SEARCH_DEBOUNCE_MS + 50);
    render({ search: '1234', page: 1, onRequest });
    wait(SEARCH_DEBOUNCE_MS + 50);

    expect(onRequest.mock.calls.map(([q]) => q)).toEqual(['|1', '12|1', '1234|1']);
});

test('changing page is not delayed', () => {
    const onRequest = jest.fn();
    render({ search: '', page: 1, onRequest });

    render({ search: '', page: 2, onRequest });

    expect(onRequest).toHaveBeenLastCalledWith('|2');
});

test('a new search that also resets the page waits, then sends once', () => {
    const onRequest = jest.fn();
    render({ search: '', page: 3, onRequest });

    render({ search: 'Filled', page: 1, onRequest }); // the tables go back to page 1 on a new search
    expect(onRequest).toHaveBeenCalledTimes(1); // nothing sent yet for page 1 with the old search

    wait(SEARCH_DEBOUNCE_MS);
    expect(onRequest).toHaveBeenCalledTimes(2);
    expect(onRequest).toHaveBeenLastCalledWith('Filled|1');
});
