/**
 * Sync queue helpers: the list query, counts for the retry popup, retrying one after another,
 * "in 5 minutes", and that the statuses and types match the PHP queue.
 */
import { readFileSync } from 'fs';
import { join } from 'path';

import { queueQuery, queueTypeCounts, retryEach, timeUntil } from '../../src/admin/components/SyncActivity/utils';
import { SYNC_QUEUE_VIEW, SYNC_QUEUE_STATUSES, SYNC_QUEUE_TYPES } from '../../src/admin/components/Constants';

const view = (overrides = {}) => ({ ...SYNC_QUEUE_VIEW, ...overrides });
const isFilter = (field, value) => ({ field, operator: 'is', value });

describe('queueQuery', () => {
    test('the first page', () => {
        expect(queueQuery(view())).toBe('limit=20&offset=0');
    });

    test('the search is sent trimmed, and left out when blank', () => {
        expect(queueQuery(view({ search: ' jo@example.test ' }))).toBe('limit=20&offset=0&search=jo%40example.test');
        expect(queueQuery(view({ search: '   ' }))).toBe('limit=20&offset=0');
    });

    test('a search with spaces is sent as %20', () => {
        expect(queueQuery(view({ search: 'timed out' }))).toBe('limit=20&offset=0&search=timed%20out');
    });

    test('a leading # on an order number is dropped, as orders are stored without it', () => {
        expect(queueQuery(view({ search: '#9572' }))).toBe('limit=20&offset=0&search=9572');
    });

    test('page 2 with both filters', () => {
        expect(queueQuery(view({ page: 2, filters: [isFilter('status', 'attention'), isFilter('type', 'customer')] }))).toBe(
            'limit=20&offset=20&status=attention&type=customer'
        );
    });
});

describe('queueTypeCounts', () => {
    test('counts orders and customers', () => {
        expect(queueTypeCounts([{ type: 'order' }, { type: 'customer' }, { type: 'order' }])).toEqual({ order: 2, customer: 1 });
    });

    test('nothing selected', () => {
        expect(queueTypeCounts([])).toEqual({ order: 0, customer: 0 });
    });
});

describe('retryEach', () => {
    test('retries one after another and tallies how each ended', async () => {
        const order = [];
        const outcomes = { 1: 'synced', 2: 'failed', 3: 'synced', 4: 'busy', 5: 'removed' };
        const retry = async (id) => {
            order.push(id);
            return { outcome: outcomes[id] };
        };
        const progress = [];

        const tally = await retryEach([1, 2, 3, 4, 5], retry, (done, total) => progress.push(`${done}/${total}`));

        expect(order).toEqual([1, 2, 3, 4, 5]);
        expect(tally).toEqual({ synced: 2, failed: 1, busy: 1, removed: 1, error: 0 });
        expect(progress).toEqual(['1/5', '2/5', '3/5', '4/5', '5/5']);
    });

    test('a request that throws is counted and the rest still run', async () => {
        const retry = jest.fn(async (id) => {
            if (2 === id) {
                throw new Error('This item is no longer in the sync queue.');
            }
            return { outcome: 'synced' };
        });

        const tally = await retryEach([1, 2, 3], retry);

        expect(retry).toHaveBeenCalledTimes(3);
        expect(tally).toMatchObject({ synced: 2, error: 1 });
    });

    test('an unknown outcome counts as failed', async () => {
        expect(await retryEach([1], async () => ({ outcome: 'weird' }))).toMatchObject({ failed: 1 });
    });

    test('nothing to retry', async () => {
        expect(await retryEach([], jest.fn())).toEqual({ synced: 0, failed: 0, busy: 0, removed: 0, error: 0 });
    });
});

describe('timeUntil', () => {
    const NOW = Date.parse('2026-11-25T03:00:00Z');
    beforeEach(() => jest.useFakeTimers({ now: NOW }));
    afterEach(() => jest.useRealTimers());

    const inSeconds = (s) => new Date(NOW + s * 1000).toISOString();

    test.each([
        [-300, 'now'], // overdue: the next sweep picks it up
        [0, 'now'],
        [59, 'now'],
        [60, 'in 1 minute'],
        [5 * 60, 'in 5 minutes'],
        [29 * 60 + 10, 'in 30 minutes'], // rounds up, never says less than is left
        [2 * 3600, 'in 2 hours'],
        [6 * 3600, 'in 6 hours'],
        [24 * 3600, 'in 1 day'],
    ])('%d seconds is "%s"', (seconds, expected) => {
        expect(timeUntil(inSeconds(seconds))).toBe(expected);
    });

    test('an invalid date is empty', () => {
        expect(timeUntil('not a date')).toBe('');
        expect(timeUntil(null)).toBe('');
    });
});

describe('matches the PHP sync queue', () => {
    const php = readFileSync(join(__dirname, '../../includes/class-atria-connector-sync-queue.php'), 'utf8');
    const values = (prefix) => [...php.matchAll(new RegExp(`const ${prefix}_\\w+\\s*=\\s*'([^']+)'`, 'g'))].map((m) => m[1]);

    test('statuses', () => {
        expect(SYNC_QUEUE_STATUSES.map(({ value }) => value)).toEqual(values('STATUS'));
    });

    test('types', () => {
        expect(SYNC_QUEUE_TYPES.map(({ value }) => value)).toEqual(values('TYPE'));
    });
});
