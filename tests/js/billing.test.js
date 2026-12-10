/**
 * Billing: plan tiers, billing periods (UTC calendar months), the period summary with its forecast, and the history.
 */
import { planIndexFor, billingPeriod, billingSummary, billingHistory, tierSeries } from '../../src/admin/components/SyncActivity/utils';
import { SYNC_PLANS } from '../../src/admin/components/Constants';

const at = (iso) => jest.useFakeTimers({ now: new Date(iso) });
afterEach(() => jest.useRealTimers());

// A sync_usage_daily row.
const day = (date, counts = {}) => ({ usage_date: date, ...counts });

describe('planIndexFor', () => {
    test.each([
        [0, 'starter'],
        [1000, 'starter'], // the limit itself is still in the tier
        [1001, 'growth'],
        [2500, 'growth'],
        [2501, 'scale'],
        [5000, 'scale'],
        [5001, 'enterprise'],
        [10000, 'enterprise'],
        [250000, 'enterprise'], // above the top limit stays on the top plan
    ])('%d events is %s', (events, plan) => {
        expect(SYNC_PLANS[planIndexFor(events)].key).toBe(plan);
    });
});

describe('plans from the API', () => {
    // As the sync activity route sends them (the account's "price").
    const apiPlans = [
        { key: 'small', name: 'Small', price: 50, events: 'Up to 200 events', limit: 200 },
        { key: 'big', name: 'Big', price: 300, events: 'Over 200 events', limit: null },
    ];

    test('the tier comes from the plans passed in', () => {
        expect(apiPlans[planIndexFor(200, apiPlans)].key).toBe('small');
        expect(apiPlans[planIndexFor(201, apiPlans)].key).toBe('big');
    });

    test('the summary and the history use them', () => {
        at('2026-12-10T12:00:00Z');
        const daily = [day('2026-12-02', { products_synced: 250 }), day('2026-11-05', { products_synced: 100 })];

        expect(apiPlans[billingSummary(daily, apiPlans).planIndex].key).toBe('big');
        expect(billingHistory(daily, apiPlans).map(({ plan, price }) => [plan, price])).toEqual([['Big', 300], ['Small', 50]]);
    });
});

describe('billingPeriod', () => {
    test('the current UTC calendar month', () => {
        at('2026-11-24T03:00:00Z');
        const period = billingPeriod(0);

        expect(period.key).toBe('2026-11');
        expect(period.start.toISOString()).toBe('2026-11-01T00:00:00.000Z');
        expect(period.end.toISOString()).toBe('2026-12-01T00:00:00.000Z');
        expect(period.days).toBe(30);
    });

    test('just after midnight UTC on the 1st is already the new period', () => {
        at('2026-12-01T00:00:01Z');
        expect(billingPeriod(0).key).toBe('2026-12');
    });

    test('a leap-year February has 29 days', () => {
        at('2028-02-10T00:00:00Z');
        expect(billingPeriod(0).days).toBe(29);
    });

    test('going back crosses into the previous year', () => {
        at('2026-01-15T00:00:00Z');
        expect(billingPeriod(1).key).toBe('2025-12');
        expect(billingPeriod(13).key).toBe('2024-12');
    });

    test('the label runs from the first to the last day', () => {
        at('2026-11-24T00:00:00Z');
        const { label } = billingPeriod(0);

        expect(label).toMatch(/1.*Nov.* to .*30.*Nov.*2026/);
    });
});

describe('billingSummary', () => {
    test('only successful syncs in this period are billable', () => {
        at('2026-11-24T12:00:00Z');
        const summary = billingSummary([
            day('2026-10-31', { products_synced: 500 }), // last period: not counted
            day('2026-11-01', { products_synced: 100, orders_synced: 20, products_failed: 7 }),
            day('2026-11-23', { customers_synced: 4, customers_failed: 1 }),
        ]);

        expect(summary.billable).toBe(124);
        expect(summary.failed).toBe(8);
        expect(summary.total).toBe(132);
        expect(SYNC_PLANS[summary.planIndex].key).toBe('starter');
    });

    test('dates with a time part still count', () => {
        at('2026-11-24T12:00:00Z');
        expect(billingSummary([day('2026-11-02T00:00:00+00:00', { products_synced: 5 })]).billable).toBe(5);
    });

    test('counts sent as strings or missing are handled', () => {
        at('2026-11-24T12:00:00Z');
        const summary = billingSummary([day('2026-11-02', { products_synced: '12', orders_synced: null, customers_synced: 'abc' })]);

        expect(summary.billable).toBe(12);
    });

    test('no forecast before 2 days of the period have passed', () => {
        at('2026-11-02T12:00:00Z'); // 1.5 days in
        expect(billingSummary([day('2026-11-01', { products_synced: 100 })]).projected).toBeNull();
    });

    test('no forecast with no billable events', () => {
        at('2026-11-20T12:00:00Z');
        expect(billingSummary([day('2026-11-05', { products_failed: 40 })]).projected).toBeNull();
    });

    test('the forecast scales the events so far to the whole period', () => {
        at('2026-11-16T00:00:00Z'); // 15 of 30 days
        const summary = billingSummary([day('2026-11-05', { products_synced: 600 })]);

        expect(summary.projected).toBe(1200);
        expect(SYNC_PLANS[summary.projectedIndex].key).toBe('growth'); // forecast moves up a tier
        expect(SYNC_PLANS[summary.planIndex].key).toBe('starter'); // but today it is still starter
    });

    test('days left rounds up and is never negative', () => {
        at('2026-11-30T23:00:00Z');
        expect(billingSummary([]).daysLeft).toBe(1);
    });

    test('an empty account is on the first plan with nothing billable', () => {
        at('2026-11-24T00:00:00Z');
        const summary = billingSummary([]);

        expect(summary).toMatchObject({ billable: 0, failed: 0, total: 0, planIndex: 0, projected: null });
    });
});

describe('billingHistory', () => {
    test('with no activity there is just the current period', () => {
        at('2026-11-24T00:00:00Z');
        const rows = billingHistory([]);

        expect(rows).toHaveLength(1);
        expect(rows[0]).toMatchObject({ period: '2026-11', current: true, billable: 0, plan: 'Starter', price: 99 });
    });

    test('newest first, back to the first active month, skipping empty past months', () => {
        at('2026-11-24T00:00:00Z');
        const rows = billingHistory([
            day('2026-08-03', { products_synced: 3000 }),
            day('2026-10-10', { orders_synced: 10, orders_failed: 2 }),
            // September has no rows: left out.
        ]);

        expect(rows.map((r) => r.period)).toEqual(['2026-11', '2026-10', '2026-08']);
        expect(rows[1]).toMatchObject({ billable: 10, failed: 2, current: false });
        expect(rows[2]).toMatchObject({ billable: 3000, plan: 'Scale', price: 249 });
    });

    test('a past month with only failures is still listed', () => {
        at('2026-11-24T00:00:00Z');
        const rows = billingHistory([day('2026-10-10', { orders_failed: 2 })]);

        expect(rows.map((r) => r.period)).toEqual(['2026-11', '2026-10']);
        expect(rows[1].billable).toBe(0);
    });

    test('several days in a month add up', () => {
        at('2026-11-24T00:00:00Z');
        const rows = billingHistory([day('2026-11-01', { products_synced: 600 }), day('2026-11-20', { products_synced: 600 })]);

        expect(rows[0]).toMatchObject({ billable: 1200, plan: 'Growth' });
    });
});

describe('tierSeries', () => {
    test('billable events add up day by day through the period, with nothing after today', () => {
        at('2026-12-03T12:00:00Z');
        const series = tierSeries([
            day('2026-12-01', { products_synced: 10, products_failed: 99 }), // failed events aren't billed
            day('2026-12-03', { orders_synced: 5 }),
            day('2026-11-30', { products_synced: 500 }), // last period
        ]);

        expect(series.days).toHaveLength(31);
        expect(series.days.slice(0, 4).map(({ billable, total }) => [billable, total])).toEqual([[10, 10], [0, 10], [5, 15], [0, null]]);
        expect(series.days[30].total).toBeNull();
    });

    test('the plan limits, without the last plan (no limit)', () => {
        expect(tierSeries([]).limits.map(({ limit }) => limit)).toEqual([1000, 2500, 5000]);
    });
});
