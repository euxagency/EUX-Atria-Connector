/**
 * Activity chart and tables: range start days, buckets (days or months), the daily breakdown rows,
 * and the number, percentage and time formats.
 */
import {
    rangeStart,
    buildBuckets,
    dailyRows,
    summariseRow,
    formatPercent,
    formatNumber,
    toCount,
    timeAgo,
} from '../../src/admin/components/SyncActivity/utils';

const NOW = '2026-11-24T03:00:00Z';
beforeEach(() => jest.useFakeTimers({ now: new Date(NOW) }));
afterEach(() => jest.useRealTimers());

const day = (date, counts = {}) => ({ usage_date: date, ...counts });
const key = (date) => date.toISOString().slice(0, 10);

describe('rangeStart', () => {
    test('7 days includes today', () => {
        expect(key(rangeStart('7d', []))).toBe('2026-11-18');
    });

    test('30 days', () => {
        expect(key(rangeStart('30d', []))).toBe('2026-10-26');
    });

    test('period starts on the 1st of this UTC month', () => {
        expect(key(rangeStart('period', []))).toBe('2026-11-01');
    });

    test('all time starts at the earliest row, in any order', () => {
        expect(key(rangeStart('all', [day('2026-09-10'), day('2026-03-02'), day('2026-10-01')]))).toBe('2026-03-02');
    });

    test('all time with no data is just today', () => {
        expect(key(rangeStart('all', []))).toBe('2026-11-24');
    });
});

describe('buildBuckets', () => {
    test('one bucket per day, days with no row are zero', () => {
        const { buckets, unit, days } = buildBuckets([day('2026-11-20', { products_synced: 5 })], '7d');

        expect(unit).toBe('day');
        expect(days).toBe(7);
        expect(buckets.map((b) => b.key)).toEqual([
            '2026-11-18', '2026-11-19', '2026-11-20', '2026-11-21', '2026-11-22', '2026-11-23', '2026-11-24',
        ]);
        expect(buckets[2].total).toBe(5);
        expect(buckets[0].total).toBe(0);
    });

    test('rows outside the range are left out of the summary', () => {
        const { summary } = buildBuckets([day('2026-11-01', { orders_synced: 50 }), day('2026-11-23', { orders_synced: 2 })], '7d');

        expect(summary.total).toBe(2);
        expect(summary.categories.orders.synced).toBe(2);
    });

    test('the summary splits synced and failed per category', () => {
        const { summary } = buildBuckets(
            [day('2026-11-23', { products_synced: 10, products_failed: 2, customers_synced: 3, orders_failed: 1 })],
            '7d'
        );

        expect(summary).toMatchObject({ synced: 13, failed: 3, total: 16 });
        expect(summary.categories.products).toEqual({ synced: 10, failed: 2, total: 12 });
        expect(summary.categories.customers).toEqual({ synced: 3, failed: 0, total: 3 });
        expect(summary.categories.orders).toEqual({ synced: 0, failed: 1, total: 1 });
    });

    test('long ranges are grouped by month', () => {
        const { buckets, unit } = buildBuckets(
            [day('2026-01-05', { products_synced: 1 }), day('2026-01-20', { products_synced: 2 }), day('2026-11-01', { products_synced: 4 })],
            'all'
        );

        expect(unit).toBe('month');
        expect(buckets).toHaveLength(11); // January to November
        expect(buckets[0]).toMatchObject({ key: '2026-01', total: 3 });
        expect(buckets[10]).toMatchObject({ key: '2026-11', total: 4 });
    });

    test('exactly 92 days stays daily, 93 becomes monthly', () => {
        expect(buildBuckets([day('2026-08-25')], 'all').unit).toBe('day'); // 92 days
        expect(buildBuckets([day('2026-08-24')], 'all').unit).toBe('month'); // 93 days
    });

    test('dates with a time part land on the right day', () => {
        const { buckets } = buildBuckets([day('2026-11-23T00:00:00+00:00', { products_synced: 9 })], '7d');

        expect(buckets.find((b) => '2026-11-23' === b.key).total).toBe(9);
    });

    test('no data gives empty buckets for the range', () => {
        const { buckets, summary } = buildBuckets([], '30d');

        expect(buckets).toHaveLength(30);
        expect(summary.total).toBe(0);
    });
});

describe('dailyRows', () => {
    test('one row per day in the range, with each category total', () => {
        const rows = dailyRows(
            [day('2026-10-01', { products_synced: 99 }), day('2026-11-23', { products_synced: 4, products_failed: 1, orders_synced: 2 })],
            '7d'
        );

        expect(rows).toEqual([
            { id: '2026-11-23', date: '2026-11-23', products: 5, customers: 0, orders: 2, failed: 1, total: 7 },
        ]);
    });
});

describe('summariseRow', () => {
    test('an empty or missing row is all zero', () => {
        expect(summariseRow(null)).toMatchObject({ synced: 0, failed: 0, total: 0 });
        expect(summariseRow({})).toMatchObject({ synced: 0, failed: 0, total: 0 });
    });

    test('the API usage block', () => {
        const usage = { products_synced: 101, customers_synced: 4, orders_synced: 3, products_failed: 0, updated_at: NOW };

        expect(summariseRow(usage)).toMatchObject({ synced: 108, failed: 0, total: 108 });
    });
});

describe('formats', () => {
    test.each([
        [0, 0, '0%'], // nothing to share
        [5, 0, '0%'],
        [0, 50, '0%'],
        [1, 200, '0.5%'], // under 10% keeps one decimal
        [19, 200, '9.5%'],
        [1, 10, '10%'],
        [1, 3, '33%'],
        [200, 200, '100%'],
    ])('formatPercent(%d, %d) is %s', (part, whole, expected) => {
        expect(formatPercent(part, whole)).toBe(expected);
    });

    test('formatNumber rounds and treats bad values as 0', () => {
        expect(formatNumber(1234.6)).toBe('1,235');
        expect(formatNumber(undefined)).toBe('0');
        expect(formatNumber('abc')).toBe('0');
    });

    test('toCount', () => {
        expect(toCount('7')).toBe(7);
        expect(toCount(null)).toBe(0);
        expect(toCount(undefined)).toBe(0);
        expect(toCount('x')).toBe(0);
    });
});

describe('timeAgo', () => {
    const ago = (seconds) => new Date(Date.parse(NOW) - seconds * 1000).toISOString();

    test.each([
        [0, 'just now'],
        [59, 'just now'],
        [60, '1 minute ago'],
        [125, '2 minutes ago'],
        [3599, '59 minutes ago'],
        [3600, '1 hour ago'],
        [20 * 3600, '20 hours ago'],
        [86399, '23 hours ago'],
        [86400, '1 day ago'],
        [3 * 86400, '3 days ago'],
    ])('%d seconds ago is "%s"', (seconds, expected) => {
        expect(timeAgo(ago(seconds))).toBe(expected);
    });

    test('a time in the future (clock skew) is just now', () => {
        expect(timeAgo(ago(-300))).toBe('just now');
    });

    test('an invalid or missing date is empty', () => {
        expect(timeAgo('not a date')).toBe('');
        expect(timeAgo(undefined)).toBe('');
    });
});
