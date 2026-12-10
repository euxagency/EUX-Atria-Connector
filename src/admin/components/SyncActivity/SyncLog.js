import { __, sprintf } from '@wordpress/i18n';
import { useState, useEffect, useMemo, useCallback } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import apiFetch from '@wordpress/api-fetch';

import {
    SYNC_LOGS_PATH,
    SYNC_LOG_ENTITIES,
    SYNC_LOG_ACTIONS,
    SYNC_LOG_STATUSES,
    SYNC_LOG_VIEW,
    SYNC_CATEGORIES,
    SEARCH_DEBOUNCE_MS,
} from '../Constants';
import useDebouncedValue from '../../hooks/useDebouncedValue';
import FieldTooltip from '../components/FieldTooltip';
import { formatNumber, logSearchState, logsQuery, logPagination, payloadJson } from './utils';

const dateTime = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

// Details cell: the message and the retry note, plus "More details" to show the whole payload as JSON.
const LogDetails = ({ item }) => {
    const [expanded, setExpanded] = useState(false);
    const payload = payloadJson(item.payload);

    return (
        <span className="atria-connector-log-message">
            <span className={'failed' === item.status ? 'atria-connector-text-failed' : ''}>
                {item.message || '-'}
            </span>
            {(item.retry_of || item.retried_at) && (
                <small className="atria-connector-muted">
                    {item.retry_of
                        ? sprintf(
                            /* translators: %s: id of the log row this one retried. */
                            __('Retry of #%s', 'atria-connector'),
                            item.retry_of
                        )
                        : __('Retried', 'atria-connector')}
                </small>
            )}
            {payload && (
                <Button
                    variant="link"
                    className="atria-connector-log-toggle"
                    aria-expanded={expanded}
                    onClick={() => setExpanded((value) => !value)}
                >
                    {expanded ? __('Hide details', 'atria-connector') : __('More details', 'atria-connector')}
                </Button>
            )}
            {payload && expanded && <pre className="atria-connector-log-payload">{payload}</pre>}
        </span>
    );
};

// Sync log table: one page at a time from the API, filtered by type, action and status,
// searched by reference (the search box) and payload (the Details filter).
const SyncLog = ({ open, reloadKey }) => {
    const [view, setView] = useState(SYNC_LOG_VIEW);
    const [logs, setLogs] = useState([]);
    const [hasMore, setHasMore] = useState(false);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    // One string for the search and filters, so a change reloads (and goes back to page 1).
    // The request waits until typing stops: settledKey catches up SEARCH_DEBOUNCE_MS after the last key.
    const searchKey = JSON.stringify(logSearchState(view));
    const settledKey = useDebouncedValue(searchKey, SEARCH_DEBOUNCE_MS);

    // Load the page when the log is open, and again when the page, settled search, filters or refresh change.
    useEffect(() => {
        // Still typing: wait for the search to settle (one request, not one per key).
        if (!open || settledKey !== searchKey) {
            return undefined;
        }
        let cancelled = false;

        const load = async () => {
            setLoading(true);
            setError('');
            try {
                const res = await apiFetch({ path: `${SYNC_LOGS_PATH}?${logsQuery(view)}` });
                if (!cancelled) {
                    setLogs(Array.isArray(res.data.logs) ? res.data.logs : []);
                    setHasMore(Boolean(res.data.has_more));
                }
            } catch (err) {
                if (!cancelled) {
                    setLogs([]);
                    setHasMore(false);
                    setError(err.message || __('Could not load the sync log.', 'atria-connector'));
                }
            } finally {
                if (!cancelled) {
                    setLoading(false);
                }
            }
        };
        load();

        return () => {
            cancelled = true;
        };
    }, [open, reloadKey, view.page, view.perPage, settledKey]);

    // A new search or filters start again from the first page.
    const changeView = (next) => {
        const changed = JSON.stringify(logSearchState(next)) !== searchKey;
        setView(changed ? { ...next, page: 1 } : next);
    };

    const fields = useMemo(() => [
        {
            id: 'created_at',
            label: __('Time', 'atria-connector'),
            enableHiding: false,
            enableSorting: false,
            render: ({ item }) => {
                const time = Date.parse(item.created_at);
                return (
                    <span className="atria-connector-nowrap">
                        {Number.isNaN(time) ? '-' : dateTime.format(new Date(time))}
                    </span>
                );
            },
        },
        {
            id: 'entity',
            label: __('Entity', 'atria-connector'),
            enableSorting: false,
            elements: SYNC_LOG_ENTITIES.map(({ value, label }) => ({ value, label })),
            filterBy: { operators: ['is'] },
            render: ({ item }) => {
                const entityInfo = SYNC_LOG_ENTITIES.find((e) => e.value === item.entity);
                const category = SYNC_CATEGORIES.find((c) => c.key === entityInfo?.category);
                return (
                    <span className="atria-connector-nowrap">
                        {category && <i className="atria-connector-swatch" style={{ background: category.color }} />}{' '}
                        {entityInfo ? entityInfo.label : item.entity}
                    </span>
                );
            },
        },
        {
            id: 'action',
            label: __('Action', 'atria-connector'),
            enableSorting: false,
            elements: SYNC_LOG_ACTIONS,
            filterBy: { operators: ['is'] },
            render: ({ item }) => {
                const actionInfo = SYNC_LOG_ACTIONS.find((a) => a.value === item.action);
                return actionInfo ? actionInfo.label : item.action || '-';
            },
        },
        {
            id: 'status',
            label: __('Status', 'atria-connector'),
            enableSorting: false,
            elements: SYNC_LOG_STATUSES,
            filterBy: { operators: ['is'] },
            render: ({ item }) => {
                const statusInfo = SYNC_LOG_STATUSES.find((s) => s.value === item.status);
                return (
                    <span className={`atria-connector-badge is-${item.status}`}>
                        {statusInfo ? statusInfo.label : item.status}
                    </span>
                );
            },
        },
        {
            id: 'reference',
            label: __('Reference', 'atria-connector'),
            // Short header, with what the reference is in a tooltip.
            header: (
                <span className="atria-connector-header-help">
                    {__('Reference', 'atria-connector')}
                    <FieldTooltip text={__('Order ID, customer email or product SKU', 'atria-connector')} />
                </span>
            ),
            enableSorting: false,
            render: ({ item }) => (item.reference ? <b className="atria-connector-num">{item.reference}</b> : '-'),
        },
        {
            id: 'details',
            label: __('Details', 'atria-connector'),
            type: 'text',
            enableSorting: false,
            // "Details contains ..." searches the payload in the API.
            filterBy: { operators: ['contains'] },
            getValue: ({ item }) => payloadJson(item.payload),
            render: ({ item }) => <LogDetails item={item} />,
        },
        {
            id: 'http_status',
            label: __('HTTP', 'atria-connector'),
            type: 'integer',
            enableSorting: false,
            // The API can't filter by HTTP status, so no filter here.
            filterBy: false,
            render: ({ item }) => (item.http_status ? item.http_status : '-'),
        },
        {
            id: 'attempt',
            label: __('Attempt', 'atria-connector'),
            type: 'integer',
            enableSorting: false,
            // The API can't filter by attempt, so no filter here.
            filterBy: false,
            render: ({ item }) => formatNumber(item.attempt || 1),
        },
    ], []);

    const paginationInfo = logPagination(view.page, view.perPage, logs.length, hasMore);

    const getItemId = useCallback((item) => String(item.id), []);

    return (
        <>
            {error && (
                <Notice status="error" isDismissible={false} className="atria-connector-notice mb-4">
                    {error}
                </Notice>
            )}
            <div className="atria-connector-dataviews has-filters">
                <DataViews
                    data={logs}
                    fields={fields}
                    view={view}
                    onChangeView={changeView}
                    paginationInfo={paginationInfo}
                    getItemId={getItemId}
                    isLoading={loading}
                    searchLabel={__('Search order ID, email or SKU', 'atria-connector')}
                    defaultLayouts={{ table: {} }}
                    empty={
                        <p className="atria-connector-empty">
                            {searchKey !== JSON.stringify(logSearchState(SYNC_LOG_VIEW))
                                ? __('No log rows match this search or these filters.', 'atria-connector')
                                : __('No sync log rows yet.', 'atria-connector')}
                        </p>
                    }
                />
            </div>
        </>
    );
};

export default SyncLog;
