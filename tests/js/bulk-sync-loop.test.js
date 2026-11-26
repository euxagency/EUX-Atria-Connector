/**
 * Bulk sync paging: the page asks the API for one page of 20 at a time until it says done,
 * adding up the counts. These use a fake API that answers each page.
 */
import {
    emptyBulkSyncTotals,
    addBulkSyncPage,
    bulkSyncNextSkip,
    runBulkSync,
} from '../../src/admin/components/Settings/utils';

// One page of the API response, as the products function returns it.
const page = (skip, { done = false, fetched = 20, created = 0, updated = 20, skipped = 0, failed = 0, errors = [] } = {}) => ({
    phase: 'sync',
    mode: 'create_update',
    skip,
    next_skip: skip + 20,
    fetched,
    done,
    created,
    updated,
    skipped,
    failed,
    errors,
});

// A fake API: answers each skip from the map, records the skips asked for.
const fakeApi = (pages) => {
    const asked = [];
    const send = async (skip) => {
        asked.push(skip);
        if (!(skip in pages)) {
            throw new Error(`No page at skip ${skip}`);
        }
        const answer = pages[skip];
        if (answer instanceof Error) {
            throw answer;
        }
        return answer;
    };
    return { send, asked };
};

describe('bulkSyncNextSkip', () => {
    test('the next page starts at next_skip', () => {
        expect(bulkSyncNextSkip(0, { done: false, next_skip: 20 })).toBe(20);
    });

    test('done ends it, whatever next_skip says', () => {
        expect(bulkSyncNextSkip(40, { done: true, next_skip: 60 })).toBeNull();
    });

    test.each([
        ['no next_skip', { done: false }],
        ['next_skip not moving forward', { done: false, next_skip: 20 }],
        ['next_skip going back', { done: false, next_skip: 0 }],
        ['next_skip not a number', { done: false, next_skip: 'abc' }],
        ['no response at all', undefined],
    ])('%s ends it, so it can never loop forever', (_, data) => {
        expect(bulkSyncNextSkip(20, data)).toBeNull();
    });

    test('done as text "true" is not done (only true is), but next_skip still moves it on', () => {
        expect(bulkSyncNextSkip(0, { done: 'true', next_skip: 20 })).toBe(20);
    });
});

describe('addBulkSyncPage', () => {
    test('counts add up and errors are kept from every page', () => {
        let totals = emptyBulkSyncTotals();
        totals = addBulkSyncPage(totals, page(0, { created: 5, updated: 15, failed: 0 }));
        totals = addBulkSyncPage(totals, page(20, { fetched: 7, created: 1, updated: 4, failed: 2, errors: [{ sku: 'A1', message: 'Bad price' }, 'Timeout'] }));

        expect(totals).toEqual({
            fetched: 27,
            created: 6,
            updated: 19,
            skipped: 0,
            failed: 2,
            errors: [{ sku: 'A1', message: 'Bad price' }, 'Timeout'],
            pages: 2,
        });
    });

    test('a page with missing counts adds nothing but still counts as a page', () => {
        expect(addBulkSyncPage(emptyBulkSyncTotals(), {})).toMatchObject({ fetched: 0, pages: 1 });
    });
});

describe('runBulkSync', () => {
    test('asks for page after page until done, then returns the overall result', async () => {
        const api = fakeApi({
            0: page(0, { created: 2, updated: 18 }),
            20: page(20, { updated: 20 }),
            40: page(40, { fetched: 5, updated: 4, failed: 1, errors: ['P-9 - No image'], done: true }),
        });

        const { totals, status } = await runBulkSync({ send: api.send });

        expect(status).toBe('done');
        expect(api.asked).toEqual([0, 20, 40]);
        expect(totals).toMatchObject({ pages: 3, fetched: 45, created: 2, updated: 42, failed: 1, errors: ['P-9 - No image'] });
    });

    test('a single page that is already done sends one request', async () => {
        const api = fakeApi({ 0: page(0, { fetched: 3, updated: 3, done: true }) });

        const { totals, status } = await runBulkSync({ send: api.send });

        expect(status).toBe('done');
        expect(api.asked).toEqual([0]);
        expect(totals.fetched).toBe(3);
    });

    test('no products at all', async () => {
        const api = fakeApi({ 0: page(0, { fetched: 0, updated: 0, done: true }) });

        const { totals, status } = await runBulkSync({ send: api.send });

        expect(status).toBe('done');
        expect(totals).toMatchObject({ pages: 1, fetched: 0 });
    });

    test('progress is reported after every page except the last', async () => {
        const api = fakeApi({ 0: page(0), 20: page(20), 40: page(40, { done: true }) });
        const progress = [];

        await runBulkSync({ send: api.send, onPage: (totals) => progress.push(totals.pages) });

        expect(progress).toEqual([1, 2]);
    });

    test('starts from the given skip', async () => {
        const api = fakeApi({ 100: page(100, { done: true }) });

        await runBulkSync({ send: api.send, skip: 100 });

        expect(api.asked).toEqual([100]);
    });

    test('reaching the page limit on the last page still counts as done', async () => {
        const api = fakeApi({ 0: page(0), 20: page(20, { done: true }) });

        const { status } = await runBulkSync({ send: api.send, maxPages: 2 });

        expect(status).toBe('done');
    });

    test('an error on a later page keeps the pages before it', async () => {
        const api = fakeApi({ 0: page(0, { updated: 20 }), 20: new Error('Product sync is turned off for this store') });

        const { totals, status, error } = await runBulkSync({ send: api.send });

        expect(status).toBe('failed');
        expect(error.message).toBe('Product sync is turned off for this store');
        expect(totals).toMatchObject({ pages: 1, updated: 20 });
        expect(api.asked).toEqual([0, 20]);
    });

    test('an error on the first page has nothing synced', async () => {
        const api = fakeApi({ 0: new Error('Timeout') });

        const { totals, status } = await runBulkSync({ send: api.send });

        expect(status).toBe('failed');
        expect(totals.pages).toBe(0);
    });

    test('an API that never says done stops at the page limit', async () => {
        const send = jest.fn(async (skip) => page(skip));

        const { totals, status } = await runBulkSync({ send, maxPages: 5 });

        expect(status).toBe('stopped');
        expect(send).toHaveBeenCalledTimes(5);
        expect(totals.pages).toBe(5);
    });

    test('an API that repeats the same skip stops instead of looping', async () => {
        const send = jest.fn(async () => ({ ...page(0), next_skip: 0 }));

        const { status } = await runBulkSync({ send });

        expect(status).toBe('done');
        expect(send).toHaveBeenCalledTimes(1);
    });
});
