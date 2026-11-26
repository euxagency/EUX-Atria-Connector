import { __, _n, sprintf } from '@wordpress/i18n';
import { useState, useEffect, useMemo, useCallback, useRef, createInterpolateElement } from '@wordpress/element';
import { Button, Card, CardBody, Notice } from '@wordpress/components';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import apiFetch from '@wordpress/api-fetch';

import Layout from './components/Layout';
import ConnectionBadge from './components/ConnectionBadge';
import Skeleton from './components/Skeleton';

import {
    SYNC_ACTIVITY_PATH,
    SETTINGS_PAGE_URL,
    SYNC_CATEGORIES,
    SYNC_RANGES,
    DEFAULT_SYNC_RANGE,
    SYNC_ACCORDIONS_DEFAULT,
    SYNC_ACCORDIONS_STORAGE_KEY,
    SYNC_EVENT_TYPES_VIEW,
    SYNC_DAILY_VIEW,
    SYNC_HISTORY_VIEW,
    SYNC_PLANS,
} from './Constants';
import ActivityChart from './SyncActivity/ActivityChart';
import Accordion from './SyncActivity/Accordion';
import CountUp from './SyncActivity/CountUp';
import PlanMeter from './SyncActivity/PlanMeter';
import SyncLog from './SyncActivity/SyncLog';
import SyncQueue from './SyncActivity/SyncQueue';
import SyncActivitySkeleton from './SyncActivity/SyncActivitySkeleton';
import {
    formatNumber,
    formatPercent,
    formatMoney,
    formatDay,
    billingSummary,
    billingHistory,
    buildBuckets,
    dailyRows,
    timeAgo,
    prefersReducedMotion,
} from './SyncActivity/utils';

// Accordions' open state.
const loadAccordions = () => {
    try {
        const saved = JSON.parse(window.localStorage.getItem(SYNC_ACCORDIONS_STORAGE_KEY) || '{}');
        return { ...SYNC_ACCORDIONS_DEFAULT, ...saved };
    } catch (e) {
        return { ...SYNC_ACCORDIONS_DEFAULT };
    }
};

// Stat tile in the strip under the billing row.
const Tile = ({ label, swatch, value, note }) => (
    <div className="atria-connector-tile">
        <p className="atria-connector-eyebrow">
            {swatch && <span className={`atria-connector-swatch atria-connector-swatch-${swatch}`} />}
            {label}
        </p>
        <p className="atria-connector-tile-value">{null === value ? '-' : <CountUp value={value} />}</p>
        <p className="atria-connector-muted">{note}</p>
    </div>
);

// The sync queue's header line: "2 retrying · 1 needs attention", or that nothing is waiting.
const queueSummary = ({ retrying = 0, attention = 0 }) => {
    if (!retrying && !attention) {
        return __('Nothing waiting', 'atria-connector');
    }
    return [
        retrying &&
            sprintf(
                /* translators: %s: number of items. */
                _n('%s retrying', '%s retrying', retrying, 'atria-connector'),
                formatNumber(retrying)
            ),
        attention &&
            sprintf(
                /* translators: %s: number of items. */
                _n('%s needs attention', '%s need attention', attention, 'atria-connector'),
                formatNumber(attention)
            ),
    ]
        .filter(Boolean)
        .join(' · ');
};

const SyncActivity = () => {
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [connected, setConnected] = useState(true);
    const [usage, setUsage] = useState(null);
    const [daily, setDaily] = useState([]);
    const [error, setError] = useState('');
    const [range, setRange] = useState(DEFAULT_SYNC_RANGE);
    const [hidden, setHidden] = useState({});
    const [selectedDay, setSelectedDay] = useState(null);
    const [open, setOpen] = useState(loadAccordions);
    const [typesView, setTypesView] = useState(SYNC_EVENT_TYPES_VIEW);
    const [dailyView, setDailyView] = useState(SYNC_DAILY_VIEW);
    const [historyView, setHistoryView] = useState(SYNC_HISTORY_VIEW);
    const [reloadKey, setReloadKey] = useState(0);
    const [environment, setEnvironment] = useState('');
    const [queueCounts, setQueueCounts] = useState({ retrying: 0, attention: 0 });
    const dailyRef = useRef(null);

    // Fetch the sync activity on load.
    useEffect(() => {
        fetchActivity();
    }, []);

    // Fetch the usage counts from backend (live from the API).
    const fetchActivity = async (refresh = false) => {
        if (refresh) {
            setRefreshing(true);
            // Refresh reloads the event log too.
            setReloadKey((key) => key + 1);
        }
        setError('');
        try {
            const res = await apiFetch({ path: SYNC_ACTIVITY_PATH });
            setConnected(res.data.connected);
            setUsage(res.data.usage || null);
            setDaily(Array.isArray(res.data.daily) ? res.data.daily : []);
            setEnvironment(res.data.environment || '');
        } catch (err) {
            setError(err.message || __('Could not load the sync activity.', 'atria-connector'));
        } finally {
            setLoading(false);
            setRefreshing(false);
        }
    };

    const toggleAccordion = (key, value = !open[key]) => {
        const next = { ...open, [key]: value };
        setOpen(next);
        try {
            window.localStorage.setItem(SYNC_ACCORDIONS_STORAGE_KEY, JSON.stringify(next));
        } catch (e) {
            // Not saved; it still works for this visit.
        }
    };

    const changeRange = (key) => {
        setRange(key);
        setSelectedDay(null);
        setDailyView((view) => ({ ...view, page: 1 }));
    };

    // Click a chart point to list that day (or month) in the daily breakdown. Click it again to clear.
    const selectBucket = (bucket) => {
        const next = selectedDay?.key === bucket.key ? null : { key: bucket.key, label: bucket.long };
        setSelectedDay(next);
        setDailyView((view) => ({ ...view, page: 1 }));

        if (next) {
            toggleAccordion('daily', true);
            window.setTimeout(() => {
                dailyRef.current?.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'nearest' });
            }, prefersReducedMotion() ? 0 : 320);
        }
    };

    const billing = useMemo(() => billingSummary(daily), [daily]);
    const plan = SYNC_PLANS[billing.planIndex];
    const nextPlan = SYNC_PLANS[billing.planIndex + 1];
    const forecastPlan = null === billing.projectedIndex ? null : SYNC_PLANS[billing.projectedIndex];
    const chart = useMemo(() => buildBuckets(daily, range), [daily, range]);
    const { summary } = chart;

    const usedCategories = SYNC_CATEGORIES.filter(({ key }) => summary.categories[key].total > 0);
    const visibleCategories = SYNC_CATEGORIES.filter(({ key }) => !hidden[key]);
    const rangeLabel = SYNC_RANGES.find((r) => r.key === range).label;
    const updatedAgo = usage?.updated_at ? timeAgo(usage.updated_at) : '';

    /* ---------- Event types table ---------- */

    const typeRows = useMemo(
        () =>
            SYNC_CATEGORIES.map(({ key, label, description, color }) => ({
                id: key,
                label,
                description,
                color,
                ...summary.categories[key],
                share: summary.total ? summary.categories[key].total / summary.total : 0,
            })),
        [summary]
    );

    const typeFields = useMemo(() => [
        {
            id: 'label',
            label: __('Event type', 'atria-connector'),
            enableHiding: false,
            render: ({ item }) => (
                <span className="atria-connector-type-name">
                    <i className="atria-connector-swatch" style={{ background: item.color }} />
                    <b>{item.label}</b>
                    <small>{item.description}</small>
                </span>
            ),
        },
        {
            id: 'synced',
            label: __('Synced', 'atria-connector'),
            type: 'integer',
            render: ({ item }) => formatNumber(item.synced),
        },
        {
            id: 'failed',
            label: __('Failed', 'atria-connector'),
            type: 'integer',
            render: ({ item }) => (
                <span className={item.failed ? 'atria-connector-text-failed' : 'atria-connector-muted'}>
                    {formatNumber(item.failed)}
                </span>
            ),
        },
        {
            id: 'total',
            label: __('Total', 'atria-connector'),
            type: 'integer',
            render: ({ item }) => <b className="atria-connector-num">{formatNumber(item.total)}</b>,
        },
        {
            id: 'share',
            label: __('Share', 'atria-connector'),
            type: 'number',
            render: ({ item }) => (
                <span className="atria-connector-type-share">
                    <span className="atria-connector-share">
                        <span style={{ width: `${item.share * 100}%`, background: item.color }} />
                    </span>
                    <small>{formatPercent(item.total, summary.total)}</small>
                </span>
            ),
        },
    ], [summary]);

    const typesTable = useMemo(
        () => filterSortAndPaginate(typeRows, typesView, typeFields),
        [typeRows, typesView, typeFields]
    );

    /* ---------- Daily breakdown table ---------- */

    const dayRows = useMemo(() => {
        const rows = dailyRows(daily, range);
        return selectedDay ? rows.filter((row) => row.date.startsWith(selectedDay.key)) : rows;
    }, [daily, range, selectedDay]);

    const dayFields = useMemo(() => [
        {
            id: 'date',
            label: __('Date', 'atria-connector'),
            enableHiding: false,
            render: ({ item }) => <span className="atria-connector-nowrap">{formatDay(item.date)}</span>,
        },
        ...SYNC_CATEGORIES.map(({ key, label, color }) => ({
            id: key,
            label,
            type: 'integer',
            header: (
                <span className="atria-connector-nowrap">
                    <i className="atria-connector-swatch" style={{ background: color }} /> {label}
                </span>
            ),
            render: ({ item }) => formatNumber(item[key]),
        })),
        {
            id: 'failed',
            label: __('Failed', 'atria-connector'),
            type: 'integer',
            render: ({ item }) => (
                <span className={item.failed ? 'atria-connector-text-failed' : 'atria-connector-muted'}>
                    {formatNumber(item.failed)}
                </span>
            ),
        },
        {
            id: 'total',
            label: __('Total', 'atria-connector'),
            type: 'integer',
            render: ({ item }) => <b className="atria-connector-num">{formatNumber(item.total)}</b>,
        },
    ], []);

    const dailyTable = useMemo(
        () => filterSortAndPaginate(dayRows, dailyView, dayFields),
        [dayRows, dailyView, dayFields]
    );

    /* ---------- Billing history table ---------- */

    const historyRows = useMemo(() => billingHistory(daily), [daily]);

    const historyFields = useMemo(() => [
        {
            id: 'period',
            label: __('Billing period', 'atria-connector'),
            enableHiding: false,
            render: ({ item }) => (
                <span className="atria-connector-nowrap">
                    <b>{item.label}</b>
                    {item.current && (
                        <span className="atria-connector-tag atria-connector-tag-soft ml-2">
                            {__('In progress', 'atria-connector')}
                        </span>
                    )}
                </span>
            ),
        },
        {
            id: 'billable',
            label: __('Billable events', 'atria-connector'),
            type: 'integer',
            render: ({ item }) => formatNumber(item.billable),
        },
        {
            id: 'failed',
            label: __('Failed (not billed)', 'atria-connector'),
            type: 'integer',
            render: ({ item }) => (
                <span className={item.failed ? 'atria-connector-text-failed' : 'atria-connector-muted'}>
                    {formatNumber(item.failed)}
                </span>
            ),
        },
        {
            id: 'plan',
            label: __('Plan', 'atria-connector'),
            render: ({ item }) => item.plan,
        },
        {
            id: 'price',
            label: __('Price', 'atria-connector'),
            type: 'integer',
            render: ({ item }) => <b className="atria-connector-num">{formatMoney(item.price)}</b>,
        },
    ], []);

    const historyTable = useMemo(
        () => filterSortAndPaginate(historyRows, historyView, historyFields),
        [historyRows, historyView, historyFields]
    );

    const getItemId = useCallback((item) => item.id, []);


    /* ---------- Render ---------- */

    const ready = !loading && !error && connected;

    // Connection status, last sync and refresh, shown in the page header.
    const headerActions = loading ? (
        <Skeleton className="atria-connector-skeleton-pill" />
    ) : !error && (
        <div className="atria-connector-status">
            <ConnectionBadge connected={connected} environment={environment} />
            {connected && (
                <span className="atria-connector-status-last">
                    {updatedAgo
                        ? sprintf(
                            /* translators: %s: time since the last sync, e.g. 5 minutes ago. */
                            __('Last sync %s', 'atria-connector'),
                            updatedAgo
                        )
                        : __('No syncs recorded yet', 'atria-connector')}
                </span>
            )}
            {connected && (
                <Button
                    className="atria-connector-btn"
                    onClick={() => fetchActivity(true)}
                    disabled={refreshing}
                    isBusy={refreshing}
                >
                    {refreshing ? __('Refreshing...', 'atria-connector') : __('Refresh', 'atria-connector')}
                </Button>
            )}
        </div>
    );

    return (
        <Layout
            title={__('Sync activity dashboard', 'atria-connector')}
            description={__('A breakdown of sync events by type, day and billing period.', 'atria-connector')}
            actions={headerActions}
        >
            {/* The dashboard's layout with placeholders until the API answers */}
            {loading && <SyncActivitySkeleton />}

            <div className={`atria-connector-sync${ready ? ' is-ready' : ''}`}>

                {!loading && error && (
                    <Card className="atria-connector-card">
                        <CardBody>
                            <Notice status="error" isDismissible={false}>{error}</Notice>
                            <Button className="atria-connector-btn mt-4" onClick={() => fetchActivity(true)}>
                                {__('Try again', 'atria-connector')}
                            </Button>
                        </CardBody>
                    </Card>
                )}

                {!loading && !error && !connected && (
                    <Card className="atria-connector-card">
                        <CardBody>
                            <p>
                                {createInterpolateElement(
                                    __('Connect the store to see its sync activity. <a>Go to Settings</a>', 'atria-connector'),
                                    { a: <a href={SETTINGS_PAGE_URL} /> }
                                )}
                            </p>
                        </CardBody>
                    </Card>
                )}

                {ready && (
                    <>
                        {/* Billing period and plan */}
                        <section className="atria-connector-billing">
                            <Card className="atria-connector-card atria-connector-usage">
                                <CardBody>
                                    <p className="atria-connector-eyebrow">{__('Billable events this billing period', 'atria-connector')}</p>
                                    <p className="atria-connector-hero"><CountUp value={billing.billable} /></p>
                                    <p className="atria-connector-muted">
                                        {sprintf(
                                            /* translators: 1: billing period, e.g. 1 Nov to 30 Nov 2026, 2: days left in it. */
                                            _n('%1$s · %2$s day left', '%1$s · %2$s days left', billing.daysLeft, 'atria-connector'),
                                            billing.period.label,
                                            formatNumber(billing.daysLeft)
                                        )}
                                    </p>

                                    <PlanMeter billable={billing.billable} planIndex={billing.planIndex} />

                                    <p className="atria-connector-usage-note">
                                        {nextPlan
                                            ? createInterpolateElement(
                                                sprintf(
                                                    /* translators: 1: events left in the tier, 2: current plan, 3: next plan, 4: next plan's price. */
                                                    __('<strong>%1$s</strong> events left in %2$s. After that the period moves to %3$s at %4$s.', 'atria-connector'),
                                                    formatNumber(Math.max(0, plan.limit - billing.billable)),
                                                    plan.name,
                                                    nextPlan.name,
                                                    formatMoney(nextPlan.price)
                                                ),
                                                { strong: <strong /> }
                                            )
                                            : sprintf(
                                                /* translators: %s: current plan. */
                                                __('You are on %s, the top tier. The price does not increase from here.', 'atria-connector'),
                                                plan.name
                                            )}
                                    </p>
                                </CardBody>
                            </Card>

                            <Card className="atria-connector-card atria-connector-plan">
                                <CardBody>
                                    <div className="atria-connector-plan-head">
                                        <div>
                                            <p className="atria-connector-eyebrow">
                                                {__('This period so far', 'atria-connector')}
                                            </p>
                                            <p className="atria-connector-plan-name">{plan.name}</p>
                                        </div>
                                        <p className="atria-connector-plan-price">
                                            <span><CountUp value={plan.price} format={formatMoney} /></span>
                                            <span>{__('/mo', 'atria-connector')}</span>
                                        </p>
                                    </div>
                                    <p className="atria-connector-plan-forecast">
                                        {forecastPlan
                                            ? createInterpolateElement(
                                                sprintf(
                                                    /* translators: 1: forecast events, 2: plan the forecast falls in, 3: its price. */
                                                    __('At the current pace the period ends near <strong>%1$s events</strong>, which is %2$s at <strong>%3$s</strong>.', 'atria-connector'),
                                                    formatNumber(billing.projected),
                                                    forecastPlan.name,
                                                    formatMoney(forecastPlan.price)
                                                ),
                                                { strong: <strong /> }
                                            )
                                            : __('A forecast appears after two days of activity.', 'atria-connector')}
                                    </p>
                                    <ul className="atria-connector-tiers">
                                        {SYNC_PLANS.map((tier, index) => (
                                            <li key={tier.key} className={index === billing.planIndex ? 'is-current' : ''}>
                                                <span>{tier.name}</span>
                                                <span>
                                                    {index === SYNC_PLANS.length - 1
                                                        ? sprintf(
                                                            /* translators: %s: events. */
                                                            __('Over %s events', 'atria-connector'),
                                                            formatNumber(SYNC_PLANS[Math.max(0, index - 1)].limit)
                                                        )
                                                        : sprintf(
                                                            /* translators: %s: events. */
                                                            __('Up to %s events', 'atria-connector'),
                                                            formatNumber(tier.limit)
                                                        )}
                                                </span>
                                                <span className="atria-connector-tiers-price">{formatMoney(tier.price)}</span>
                                                {index === billing.planIndex
                                                    ? <span className="atria-connector-tag">{__('Now', 'atria-connector')}</span>
                                                    : <span />}
                                            </li>
                                        ))}
                                    </ul>
                                </CardBody>
                            </Card>
                        </section>

                        {/* Stat strip for the selected range */}
                        <Card className="atria-connector-card atria-connector-tiles">
                            <Tile
                                label={__('Successful', 'atria-connector')}
                                swatch="ok"
                                value={summary.synced}
                                note={sprintf(
                                    /* translators: 1: share of events, 2: range, e.g. 30 days. */
                                    __('%1$s of events · %2$s', 'atria-connector'),
                                    formatPercent(summary.synced, summary.total),
                                    rangeLabel
                                )}
                            />
                            <Tile
                                label={__('Failed', 'atria-connector')}
                                swatch="bad"
                                value={summary.failed}
                                note={sprintf(
                                    /* translators: 1: share of events, 2: range, e.g. 30 days. */
                                    __('%1$s of events · %2$s', 'atria-connector'),
                                    formatPercent(summary.failed, summary.total),
                                    rangeLabel
                                )}
                            />
                            <Tile
                                label={__('Daily average', 'atria-connector')}
                                value={Math.round(summary.total / Math.max(1, chart.days))}
                                note={sprintf(
                                    /* translators: %s: range, e.g. 30 days. */
                                    __('Events per day · %s', 'atria-connector'),
                                    rangeLabel
                                )}
                            />
                            <Tile
                                label={__('Forecast for the period', 'atria-connector')}
                                value={forecastPlan ? billing.projected : null}
                                note={forecastPlan
                                    ? sprintf(
                                        /* translators: 1: plan name, 2: its price. */
                                        __('Would be billed as %1$s, %2$s.', 'atria-connector'),
                                        forecastPlan.name,
                                        formatMoney(forecastPlan.price)
                                    )
                                    : __('Appears after two days of activity.', 'atria-connector')}
                            />
                        </Card>

                        {/* Activity chart */}
                        <Card className="atria-connector-card atria-connector-activity">
                            <CardBody>
                                <div className="atria-connector-activity-head">
                                    <div>
                                        <h2 className="atria-connector-h2">{__('Activity', 'atria-connector')}</h2>
                                        <p className="atria-connector-muted">
                                            {sprintf(
                                                /* translators: 1: range, 2: number of events, 3: success rate. */
                                                _n(
                                                    '%1$s · %2$s event · %3$s successful',
                                                    '%1$s · %2$s events · %3$s successful',
                                                    summary.total,
                                                    'atria-connector'
                                                ),
                                                rangeLabel,
                                                formatNumber(summary.total),
                                                formatPercent(summary.synced, summary.total)
                                            )}
                                        </p>
                                    </div>
                                    <div className="atria-connector-controls">
                                        <div className="atria-connector-seg" role="group" aria-label={__('Range', 'atria-connector')}>
                                            {SYNC_RANGES.map(({ key, label, disabled, reason }) => (
                                                <Button
                                                    key={key}
                                                    className={range === key ? 'is-active' : ''}
                                                    aria-pressed={range === key}
                                                    disabled={disabled}
                                                    title={disabled ? reason : undefined}
                                                    onClick={() => changeRange(key)}
                                                >
                                                    {label}
                                                </Button>
                                            ))}
                                        </div>
                                        <div className="atria-connector-seg" role="group" aria-label={__('Chart', 'atria-connector')}>
                                            <Button className="is-active" aria-pressed>
                                                {__('Trend', 'atria-connector')}
                                            </Button>
                                            <Button disabled title={__('Coming soon.', 'atria-connector')}>
                                                {__('Against tiers', 'atria-connector')}
                                            </Button>
                                        </div>
                                    </div>
                                </div>

                                {summary.total > 0 ? (
                                    <>
                                        <div className="atria-connector-legend">
                                            {usedCategories.map(({ key, label, color }) => (
                                                <Button
                                                    key={key}
                                                    className={`atria-connector-legend-item${hidden[key] ? ' is-off' : ''}`}
                                                    aria-pressed={!hidden[key]}
                                                    onClick={() => setHidden({ ...hidden, [key]: !hidden[key] })}
                                                >
                                                    <i className="atria-connector-swatch" style={{ background: color }} />
                                                    {label}
                                                </Button>
                                            ))}
                                        </div>
                                        <ActivityChart
                                            buckets={chart.buckets}
                                            unit={chart.unit}
                                            categories={visibleCategories}
                                            selectedKey={selectedDay?.key}
                                            onSelect={selectBucket}
                                            drawKey={`${range}-${visibleCategories.map(({ key }) => key).join()}`}
                                        />
                                        <p className="atria-connector-hint">
                                            {selectedDay
                                                ? sprintf(
                                                    /* translators: %s: selected day or month. */
                                                    __('Showing %s in the daily breakdown. Click the point again to clear.', 'atria-connector'),
                                                    selectedDay.label
                                                )
                                                : __('Click a point to list it in the daily breakdown. Click a legend item to leave it out.', 'atria-connector')}
                                        </p>
                                    </>
                                ) : (
                                    <p className="atria-connector-empty atria-connector-empty-chart">
                                        {__('No events in this range yet. They will appear here as soon as something syncs with Atria.', 'atria-connector')}
                                    </p>
                                )}
                            </CardBody>
                        </Card>

                        {/* Event types */}
                        <Accordion
                            title={__('Event types', 'atria-connector')}
                            open={open.types}
                            onToggle={() => toggleAccordion('types')}
                            summary={
                                <>
                                    {sprintf(
                                        /* translators: %s: number of event types with activity. */
                                        _n('%s type active', '%s types active', usedCategories.length, 'atria-connector'),
                                        formatNumber(usedCategories.length)
                                    )}
                                    <span className="atria-connector-mini" aria-hidden="true">
                                        {usedCategories.map(({ key, color }) => (
                                            <i key={key} style={{ flexGrow: summary.categories[key].total, background: color }} />
                                        ))}
                                    </span>
                                </>
                            }
                        >
                            <div className="atria-connector-dataviews">
                                <DataViews
                                    data={typesTable.data}
                                    fields={typeFields}
                                    view={typesView}
                                    onChangeView={setTypesView}
                                    paginationInfo={typesTable.paginationInfo}
                                    getItemId={getItemId}
                                    search={false}
                                    defaultLayouts={{ table: {} }}
                                />
                            </div>
                        </Accordion>

                        {/* Daily breakdown */}
                        <Accordion
                            ref={dailyRef}
                            title={__('Daily breakdown', 'atria-connector')}
                            open={open.daily}
                            onToggle={() => toggleAccordion('daily')}
                            summary={[
                                sprintf(
                                    /* translators: %s: number of days. */
                                    _n('%s day with activity', '%s days with activity', dayRows.length, 'atria-connector'),
                                    formatNumber(dayRows.length)
                                ),
                                selectedDay ? selectedDay.label : rangeLabel,
                            ].join(' · ')}
                        >
                            {/* Only while a chart point is selected: click to clear it. */}
                            {selectedDay && (
                                <div className="atria-connector-chips">
                                    <Button
                                        className="atria-connector-filterchip"
                                        title={__('Clear the day filter', 'atria-connector')}
                                        onClick={() => setSelectedDay(null)}
                                    >
                                        {selectedDay.label} <span aria-hidden="true">×</span>
                                    </Button>
                                </div>
                            )}
                            <div className="atria-connector-dataviews">
                                <DataViews
                                    data={dailyTable.data}
                                    fields={dayFields}
                                    view={dailyView}
                                    onChangeView={setDailyView}
                                    paginationInfo={dailyTable.paginationInfo}
                                    getItemId={getItemId}
                                    search={false}
                                    defaultLayouts={{ table: {} }}
                                />
                            </div>
                        </Accordion>

                        {/* Sync log, loaded from the API when opened */}
                        <Accordion
                            title={__('Sync queue', 'atria-connector')}
                            open={open.queue}
                            onToggle={() => toggleAccordion('queue')}
                            summary={queueSummary(queueCounts)}
                        >
                            <SyncQueue
                                reloadKey={reloadKey}
                                connected={connected}
                                onCounts={setQueueCounts}
                                onSynced={() => fetchActivity(true)}
                            />
                        </Accordion>

                        <Accordion
                            title={__('Event log', 'atria-connector')}
                            open={open.log}
                            onToggle={() => toggleAccordion('log')}
                            summary={__('Newest first · filter by type and status', 'atria-connector')}
                        >
                            <SyncLog open={open.log} reloadKey={reloadKey} />
                        </Accordion>

                        <Accordion
                            title={__('Billing history', 'atria-connector')}
                            open={open.history}
                            onToggle={() => toggleAccordion('history')}
                            summary={sprintf(
                                /* translators: 1: number of billing periods, 2: current period's price. */
                                _n('%1$s period · current %2$s', '%1$s periods · current %2$s', historyRows.length, 'atria-connector'),
                                formatNumber(historyRows.length),
                                formatMoney(plan.price)
                            )}
                        >
                            <div className="atria-connector-dataviews">
                                <DataViews
                                    data={historyTable.data}
                                    fields={historyFields}
                                    view={historyView}
                                    onChangeView={setHistoryView}
                                    paginationInfo={historyTable.paginationInfo}
                                    getItemId={getItemId}
                                    search={false}
                                    defaultLayouts={{ table: {} }}
                                />
                            </div>
                        </Accordion>

                        <footer className="atria-connector-foot">
                            <p>
                                {__('Every product, customer and order sync with Atria counts as one event. The plan follows the number of successful events in each billing period. Failed syncs are not billed. Daily counts use UTC dates.', 'atria-connector')}
                            </p>
                            <p>
                                {createInterpolateElement(__('Atria Connector by <a>EUX Digital</a>', 'atria-connector'), {
                                    a: <a href="https://eux.com.au" target="_blank" rel="noopener noreferrer" />,
                                })}
                            </p>
                        </footer>
                    </>
                )}
            </div>
        </Layout>
    );
};

export default SyncActivity;
