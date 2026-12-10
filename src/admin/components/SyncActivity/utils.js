import { __, _n, sprintf } from '@wordpress/i18n';

import {
    SYNC_CATEGORIES,
    SYNC_RANGES,
    SYNC_MONTHLY_AFTER_DAYS,
    SYNC_PLANS,
    SYNC_CURRENCY,
    SYNC_FORECAST_MIN_DAYS,
} from '../Constants';

const DAY_MS = 86400000;

const numberFormat = new Intl.NumberFormat();
export const formatNumber = (value) => numberFormat.format(Math.round(Number(value) || 0));

// Share as a percentage, with one decimal under 10%.
export const formatPercent = (part, whole) => {
    if (!whole) {
        return '0%';
    }
    const value = (part / whole) * 100;
    return `${value > 0 && value < 10 ? value.toFixed(1) : Math.round(value)}%`;
};

export const toCount = (value) => Number(value) || 0;

// Dates from the API are UTC calendar days (YYYY-MM-DD).
export const toDateKey = (date) => date.toISOString().slice(0, 10);
const fromDateKey = (key) => new Date(`${key}T00:00:00Z`);

const dayLabel = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', timeZone: 'UTC' });
const dayLong = new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
const monthLabel = new Intl.DateTimeFormat(undefined, { month: 'short', year: '2-digit', timeZone: 'UTC' });
const monthLong = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' });

export const formatDay = (key) => dayLong.format(fromDateKey(key));

// Empty counts: per category synced, failed and total, plus overall totals.
const emptyCounts = () => ({
    synced: 0,
    failed: 0,
    total: 0,
    categories: SYNC_CATEGORIES.reduce((acc, { key }) => {
        acc[key] = { synced: 0, failed: 0, total: 0 };
        return acc;
    }, {}),
});

// Add one API row (sync_usage or a sync_usage_daily row) to counts.
const addRow = (counts, row) => {
    SYNC_CATEGORIES.forEach(({ key }) => {
        const synced = toCount(row?.[`${key}_synced`]);
        const failed = toCount(row?.[`${key}_failed`]);
        const category = counts.categories[key];

        category.synced += synced;
        category.failed += failed;
        category.total += synced + failed;
        counts.synced += synced;
        counts.failed += failed;
        counts.total += synced + failed;
    });
    return counts;
};

export const summariseRow = (row) => addRow(emptyCounts(), row);

// Sum several counts objects.
const sumCounts = (list) =>
    list.reduce((acc, counts) => {
        SYNC_CATEGORIES.forEach(({ key }) => {
            ['synced', 'failed', 'total'].forEach((field) => {
                acc.categories[key][field] += counts.categories[key][field];
            });
        });
        acc.synced += counts.synced;
        acc.failed += counts.failed;
        acc.total += counts.total;
        return acc;
    }, emptyCounts());

/* ---------- Billing ---------- */

const moneyFormat = new Intl.NumberFormat(undefined, {
    style: 'currency',
    currency: SYNC_CURRENCY,
    currencyDisplay: 'narrowSymbol',
    maximumFractionDigits: 0,
});
export const formatMoney = (value) => moneyFormat.format(Math.round(Number(value) || 0));

const periodDay = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', timeZone: 'UTC' });
const periodDayYear = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });

/**
 * A billing period: the UTC calendar month, offset months back from the current one.
 *
 * @param {number} offset  0 = current period, 1 = the one before, and so on.
 * @return {{key: string, start: Date, end: Date, days: number, label: string}} end is the first day after the period.
 */
export const billingPeriod = (offset = 0) => {
    const now = new Date();
    const start = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - offset, 1));
    const end = new Date(Date.UTC(start.getUTCFullYear(), start.getUTCMonth() + 1, 1));
    const lastDay = new Date(end.getTime() - DAY_MS);

    return {
        key: toDateKey(start).slice(0, 7),
        start,
        end,
        days: Math.round((end - start) / DAY_MS),
        label: sprintf(
            /* translators: 1: first day of the billing period, 2: last day of the billing period. */
            __('%1$s to %2$s', 'atria-connector'),
            periodDay.format(start),
            periodDayYear.format(lastDay)
        ),
    };
};

// Index in plans of the tier a number of billable events falls in (the last plan has no limit).
export const planIndexFor = (events, plans = SYNC_PLANS) => {
    const last = plans.length - 1;
    const index = plans.findIndex((plan, i) => i === last || events <= plan.limit);
    return -1 === index ? last : index;
};

/**
 * The current billing period so far: billable (successful) events, the tier they fall in and a forecast.
 * The forecast scales the events so far to the whole period, once SYNC_FORECAST_MIN_DAYS have passed.
 */
export const billingSummary = (daily, plans = SYNC_PLANS) => {
    const period = billingPeriod(0);
    const from = toDateKey(period.start);
    const counts = daily
        .filter((row) => String(row.usage_date).slice(0, 10) >= from)
        .reduce((acc, row) => addRow(acc, row), emptyCounts());

    const now = Date.now();
    const elapsedDays = Math.min(period.days, Math.max(0, (now - period.start.getTime()) / DAY_MS));
    const daysLeft = Math.max(0, Math.ceil((period.end.getTime() - now) / DAY_MS));
    const projected =
        elapsedDays >= SYNC_FORECAST_MIN_DAYS && counts.synced > 0
            ? Math.round((counts.synced * period.days) / elapsedDays)
            : null;

    return {
        period,
        billable: counts.synced,
        failed: counts.failed,
        total: counts.total,
        daysLeft,
        planIndex: planIndexFor(counts.synced, plans),
        projected,
        projectedIndex: null === projected ? null : planIndexFor(projected, plans),
    };
};

/* ---------- Ranges ---------- */

// The first UTC day of a range. Period, 7 days and 30 days all count forward from the start of the billing period.
export const rangeStart = (rangeKey, daily) => {
    if ('all' !== rangeKey) {
        return billingPeriod(0).start;
    }

    const first = daily.map((row) => String(row.usage_date).slice(0, 10)).sort()[0];
    return first ? fromDateKey(first) : fromDateKey(toDateKey(new Date()));
};

// The last UTC day of a range: the period's last day, 7 or 30 days on from its start, or today for all time.
export const rangeEnd = (rangeKey, daily) => {
    const range = SYNC_RANGES.find((r) => r.key === rangeKey);

    if ('period' === rangeKey) {
        return new Date(billingPeriod(0).end.getTime() - DAY_MS);
    }
    if (range?.days) {
        return new Date(rangeStart(rangeKey, daily).getTime() + (range.days - 1) * DAY_MS);
    }

    return fromDateKey(toDateKey(new Date()));
};

// A range's dates as text, e.g. "1 Dec to 7 Dec 2026".
export const rangeDates = (rangeKey, daily) =>
    sprintf(
        /* translators: 1: first day of the range, 2: last day of the range. */
        __('%1$s to %2$s', 'atria-connector'),
        periodDay.format(rangeStart(rangeKey, daily)),
        periodDayYear.format(rangeEnd(rangeKey, daily))
    );

/**
 * Chart buckets for a range, running forward from its first day to its last: one per day, or one per month for
 * long ranges. Days with no row count as zero; days after today are marked future and have no counts yet.
 *
 * @return {{buckets: Array, unit: string, days: number, elapsed: number, summary: Object}} elapsed: days up to today.
 */
export const buildBuckets = (daily, rangeKey) => {
    const byDate = {};
    daily.forEach((row) => {
        byDate[String(row.usage_date).slice(0, 10)] = row;
    });

    const todayKey = toDateKey(new Date());
    const today = fromDateKey(todayKey);
    const start = rangeStart(rangeKey, daily);
    const end = rangeEnd(rangeKey, daily);
    const days = Math.round((end - start) / DAY_MS) + 1;
    const elapsed = Math.max(0, Math.min(days, Math.round((today - start) / DAY_MS) + 1));
    const unit = days > SYNC_MONTHLY_AFTER_DAYS ? 'month' : 'day';

    const buckets = [];
    const index = {};

    for (let time = start.getTime(); time <= end.getTime(); time += DAY_MS) {
        const date = new Date(time);
        const dateKey = toDateKey(date);
        const key = 'month' === unit ? dateKey.slice(0, 7) : dateKey;

        if (!(key in index)) {
            index[key] = buckets.length;
            buckets.push({
                key,
                label: 'month' === unit ? monthLabel.format(date) : dayLabel.format(date),
                long: 'month' === unit ? monthLong.format(date) : dayLong.format(date),
                future: dateKey > todayKey,
                ...emptyCounts(),
            });
        }

        if (dateKey <= todayKey && byDate[dateKey]) {
            addRow(buckets[index[key]], byDate[dateKey]);
        }
    }

    return { buckets, unit, days, elapsed, summary: sumCounts(buckets) };
};

/**
 * The "Against tiers" chart: billable (successful) events added up day by day through the current billing period,
 * and the plan limits to compare them with. Days after today have no running total.
 *
 * @param {Array} daily  sync_usage_daily rows.
 * @param {Array} plans  Plans, cheapest first; the last has no limit.
 * @return {{period: Object, days: Array, limits: Array}} days: { key, label, long, billable, total (null after today) }.
 */
export const tierSeries = (daily, plans = SYNC_PLANS) => {
    const period = billingPeriod(0);
    const today = toDateKey(new Date());
    const byDate = {};
    daily.forEach((row) => {
        byDate[String(row.usage_date).slice(0, 10)] = row;
    });

    let running = 0;
    const days = [];

    for (let i = 0; i < period.days; i++) {
        const date = new Date(period.start.getTime() + i * DAY_MS);
        const key = toDateKey(date);
        const future = key > today;
        const billable = future || !byDate[key] ? 0 : addRow(emptyCounts(), byDate[key]).synced;

        running += billable;
        days.push({ key, label: dayLabel.format(date), long: dayLong.format(date), billable, total: future ? null : running });
    }

    const limits = plans
        .filter(({ limit }) => Number.isFinite(limit))
        .map(({ key, name, limit }) => ({ key, name, limit }));

    return { period, days, limits };
};

// Daily rows within a range, for the daily breakdown table.
export const dailyRows = (daily, rangeKey) => {
    const from = toDateKey(rangeStart(rangeKey, daily));
    const to = toDateKey(rangeEnd(rangeKey, daily));

    return daily
        .map((row) => ({ ...row, usage_date: String(row.usage_date).slice(0, 10) }))
        .filter((row) => row.usage_date >= from && row.usage_date <= to)
        .map((row) => {
            const counts = summariseRow(row);
            const item = { id: row.usage_date, date: row.usage_date, failed: counts.failed, total: counts.total };
            SYNC_CATEGORIES.forEach(({ key }) => {
                item[key] = counts.categories[key].total;
            });
            return item;
        });
};

/**
 * A query string from params, percent-encoded (a space is %20, not + as URLSearchParams writes it).
 * Empty values are left out.
 *
 * @param {Object} params  Name to value.
 * @return {string} e.g. "limit=20&offset=0&payload=Not%20Found".
 */
export const toQuery = (params) =>
    Object.entries(params)
        .filter(([, value]) => '' !== value && null !== value && undefined !== value)
        .map(([name, value]) => `${encodeURIComponent(name)}=${encodeURIComponent(String(value))}`)
        .join('&');

/* ---------- Sync log ---------- */

// The value of a filter on a field ("is" by default, or e.g. "contains"), trimmed, or '' when it isn't filtered.
export const logFilterValue = (view, field, operator = 'is') => {
    const filter = view?.filters?.find((f) => f.field === field && operator === f.operator);
    return filter?.value ? String(filter.value).trim() : '';
};

// The search and filters a sync log view asks the API for.
export const logSearchState = (view) => ({
    entity: logFilterValue(view, 'entity'),
    status: logFilterValue(view, 'status'),
    action: logFilterValue(view, 'action'),
    reference: (view?.search || '').trim().replace(/^#/, ''),
    payload: logFilterValue(view, 'details', 'contains'),
});

// The query string for one page of the sync log: limit, offset, and the search and filters when set.
// The search box searches the reference; the Details "contains" filter searches the payload.
export const logsQuery = (view) => {
    const { entity, status, action, reference, payload } = logSearchState(view);

    return toQuery({
        limit: view.perPage,
        offset: (Math.max(1, view.page) - 1) * view.perPage,
        entity,
        status,
        action,
        reference,
        payload,
    });
};

// DataViews paging for the sync log. The API has no total, so count up to the rows seen so far,
// plus a next page when there is more.
export const logPagination = (page, perPage, rowCount, hasMore) => ({
    totalItems: (page - 1) * perPage + rowCount + (hasMore ? 1 : 0),
    totalPages: page + (hasMore ? 1 : 0),
});

// A log row's whole payload as pretty JSON, or '' when there is none (null, empty object or list, blank text).
// Text that is JSON is pretty-printed too; other text is shown as it is.
export const payloadJson = (payload) => {
    if (null === payload || undefined === payload) {
        return '';
    }
    if ('string' === typeof payload) {
        const text = payload.trim();
        if ('' === text) {
            return '';
        }
        try {
            return payloadJson(JSON.parse(text));
        } catch (e) {
            return text;
        }
    }
    if ('object' === typeof payload && 0 === Object.keys(payload).length) {
        return '';
    }
    return JSON.stringify(payload, null, 2);
};

/* ---------- Sync queue ---------- */

// The query string for one page of the sync queue: limit, offset, and the search and filters when set.
export const queueQuery = (view) => {
    const status = logFilterValue(view, 'status');
    const type = logFilterValue(view, 'type');
    // Orders show as "#9572", so a leading # is dropped to match the stored order number.
    const search = (view.search || '').trim().replace(/^#/, '');

    return toQuery({
        limit: view.perPage,
        offset: (Math.max(1, view.page) - 1) * view.perPage,
        search,
        status,
        type,
    });
};

// How many orders and customers are in a list of queue items, e.g. for the retry popup.
export const queueTypeCounts = (items) =>
    items.reduce(
        (acc, { type }) => ({ ...acc, [type]: (acc[type] || 0) + 1 }),
        { order: 0, customer: 0 }
    );

/**
 * Retry queue items one after another (each can wait up to a minute and a half on Atria).
 *
 * @param {number[]} ids         Queue item ids.
 * @param {Function} retry       Retries one: (id) => Promise of { outcome }; may throw.
 * @param {Function} onProgress  Called after each with (done, total).
 * @return {Promise<Object>} How many ended each way: synced, failed, busy, removed, error.
 */
export const retryEach = async (ids, retry, onProgress = () => {}) => {
    const tally = { synced: 0, failed: 0, busy: 0, removed: 0, error: 0 };

    for (let i = 0; i < ids.length; i++) {
        try {
            const { outcome } = await retry(ids[i]);
            tally[outcome in tally ? outcome : 'failed'] += 1;
        } catch (e) {
            // e.g. the item was removed meanwhile, or the request itself failed.
            tally.error += 1;
        }
        onProgress(i + 1, ids.length);
    }

    return tally;
};

// e.g. "in 5 minutes" from an ISO date, or "now" when it is due.
export const timeUntil = (iso) => {
    const time = Date.parse(iso);
    if (Number.isNaN(time)) {
        return '';
    }

    const seconds = Math.round((time - Date.now()) / 1000);

    if (seconds < 60) {
        return __('now', 'atria-connector');
    }
    if (seconds < 3600) {
        const minutes = Math.ceil(seconds / 60);
        /* translators: %s: number of minutes. */
        return sprintf(_n('in %s minute', 'in %s minutes', minutes, 'atria-connector'), formatNumber(minutes));
    }
    if (seconds < 86400) {
        const hours = Math.round(seconds / 3600);
        /* translators: %s: number of hours. */
        return sprintf(_n('in %s hour', 'in %s hours', hours, 'atria-connector'), formatNumber(hours));
    }
    const days = Math.round(seconds / 86400);
    /* translators: %s: number of days. */
    return sprintf(_n('in %s day', 'in %s days', days, 'atria-connector'), formatNumber(days));
};

// e.g. "5 minutes ago" from an ISO date.
export const timeAgo = (iso) => {
    const time = Date.parse(iso);
    if (Number.isNaN(time)) {
        return '';
    }

    const seconds = Math.max(0, Math.round((Date.now() - time) / 1000));

    if (seconds < 60) {
        return __('just now', 'atria-connector');
    }
    if (seconds < 3600) {
        const minutes = Math.floor(seconds / 60);
        /* translators: %s: number of minutes. */
        return sprintf(_n('%s minute ago', '%s minutes ago', minutes, 'atria-connector'), formatNumber(minutes));
    }
    if (seconds < 86400) {
        const hours = Math.floor(seconds / 3600);
        /* translators: %s: number of hours. */
        return sprintf(_n('%s hour ago', '%s hours ago', hours, 'atria-connector'), formatNumber(hours));
    }
    const days = Math.floor(seconds / 86400);
    /* translators: %s: number of days. */
    return sprintf(_n('%s day ago', '%s days ago', days, 'atria-connector'), formatNumber(days));
};

// A round axis maximum at or above value.
export const niceMax = (value) => {
    if (value <= 4) {
        return 4;
    }
    const magnitude = Math.pow(10, Math.floor(Math.log10(value)));
    const step = [1, 2, 4, 5, 10].find((s) => value <= s * magnitude);
    return (step || 10) * magnitude;
};

/**
 * Smooth SVG path through points (monotone cubic), so the curve never overshoots a point.
 *
 * @param {Array<[number, number]>} points  [x, y] pairs, left to right.
 * @return {string} Path data.
 */
export const curvePath = (points) => {
    const n = points.length;
    if (!n) {
        return '';
    }

    const fixed = (value) => value.toFixed(1);
    let path = `M${fixed(points[0][0])} ${fixed(points[0][1])}`;

    if (n < 3) {
        for (let i = 1; i < n; i++) {
            path += ` L${fixed(points[i][0])} ${fixed(points[i][1])}`;
        }
        return path;
    }

    const slopes = [];
    for (let i = 0; i < n - 1; i++) {
        slopes.push((points[i + 1][1] - points[i][1]) / (points[i + 1][0] - points[i][0]));
    }

    const tangents = [slopes[0]];
    for (let i = 1; i < n - 1; i++) {
        tangents.push(slopes[i - 1] * slopes[i] <= 0 ? 0 : (slopes[i - 1] + slopes[i]) / 2);
    }
    tangents.push(slopes[n - 2]);

    for (let i = 0; i < n - 1; i++) {
        if (0 === slopes[i]) {
            tangents[i] = 0;
            tangents[i + 1] = 0;
            continue;
        }
        const a = tangents[i] / slopes[i];
        const b = tangents[i + 1] / slopes[i];
        const sum = a * a + b * b;
        if (sum > 9) {
            const tau = 3 / Math.sqrt(sum);
            tangents[i] = tau * a * slopes[i];
            tangents[i + 1] = tau * b * slopes[i];
        }
    }

    for (let i = 0; i < n - 1; i++) {
        const dx = (points[i + 1][0] - points[i][0]) / 3;
        path +=
            ` C${fixed(points[i][0] + dx)} ${fixed(points[i][1] + tangents[i] * dx)}` +
            ` ${fixed(points[i + 1][0] - dx)} ${fixed(points[i + 1][1] - tangents[i + 1] * dx)}` +
            ` ${fixed(points[i + 1][0])} ${fixed(points[i + 1][1])}`;
    }

    return path;
};

export const prefersReducedMotion = () =>
    Boolean(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
