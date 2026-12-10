import { __, _n, sprintf } from '@wordpress/i18n';
import { useState, useEffect, useMemo, useCallback } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import apiFetch from '@wordpress/api-fetch';

import {
    SYNC_QUEUE_PATH,
    SYNC_QUEUE_STATUSES,
    SYNC_QUEUE_TYPES,
    SYNC_QUEUE_VIEW,
    SYNC_CATEGORIES,
    SEARCH_DEBOUNCE_MS,
} from '../Constants';
import useDebouncedValue from '../../hooks/useDebouncedValue';
import useLeaveWarning from '../../hooks/useLeaveWarning';
import { formatNumber, logFilterValue as filterValue, queueQuery, queueTypeCounts, retryEach, timeAgo, timeUntil } from './utils';
import ConfirmModal from '../components/ConfirmModal';

const retryOne = async (id) => {
    const res = await apiFetch({ path: `${SYNC_QUEUE_PATH}/${id}/retry`, method: 'POST' });
    return res.data;
};

// "8 synced · 1 still failing" after a retry run.
const tallyText = (tally) =>
    [
        tally.synced &&
            sprintf(
                /* translators: %s: number of items. */
                _n('%s synced', '%s synced', tally.synced, 'atria-connector'),
                formatNumber(tally.synced)
            ),
        tally.failed &&
            sprintf(
                /* translators: %s: number of items. */
                _n('%s still failing', '%s still failing', tally.failed, 'atria-connector'),
                formatNumber(tally.failed)
            ),
        tally.busy &&
            sprintf(
                /* translators: %s: number of items. */
                _n('%s already syncing, tried again shortly', '%s already syncing, tried again shortly', tally.busy, 'atria-connector'),
                formatNumber(tally.busy)
            ),
        tally.removed &&
            sprintf(
                /* translators: %s: number of items. */
                _n('%s no longer exists, removed', '%s no longer exist, removed', tally.removed, 'atria-connector'),
                formatNumber(tally.removed)
            ),
        tally.error &&
            sprintf(
                /* translators: %s: number of items. */
                _n('%s could not be retried', '%s could not be retried', tally.error, 'atria-connector'),
                formatNumber(tally.error)
            ),
    ]
        .filter(Boolean)
        .join(' · ');

// Sync queue table: orders and sign-ups this store couldn't send to Atria, with Retry and Remove.
const SyncQueue = ({ reloadKey, connected, onCounts, onSynced }) => {
    const [view, setView] = useState(SYNC_QUEUE_VIEW);
    const [items, setItems] = useState([]);
    const [total, setTotal] = useState(0);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [reload, setReload] = useState(0);
    const [confirm, setConfirm] = useState(null); // { kind: retry|retry-all|remove, items }
    const [progress, setProgress] = useState(null); // { done, total }
    const [notice, setNotice] = useState(null); // { status, text }

    const status = filterValue(view, 'status');
    const type = filterValue(view, 'type');
    const search = view.search || '';
    const busy = null !== progress;

    // Retries run one by one from this tab, so leaving stops the rest: ask first.
    useLeaveWarning(busy);

    // The request waits until typing stops, so a search doesn't call the server on every key.
    const searchKey = JSON.stringify({ status, type, search });
    const settledKey = useDebouncedValue(searchKey, SEARCH_DEBOUNCE_MS);

    useEffect(() => {
        if (settledKey !== searchKey) {
            return undefined;
        }
        let cancelled = false;

        const load = async () => {
            setLoading(true);
            setError('');
            try {
                const res = await apiFetch({ path: `${SYNC_QUEUE_PATH}?${queueQuery(view)}` });
                if (!cancelled) {
                    setItems(Array.isArray(res.data.items) ? res.data.items : []);
                    setTotal(Number(res.data.total) || 0);
                    onCounts?.(res.data.counts || {});
                }
            } catch (err) {
                if (!cancelled) {
                    setItems([]);
                    setTotal(0);
                    setError(err.message || __('Could not load the sync queue.', 'atria-connector'));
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
    }, [reloadKey, reload, view.page, view.perPage, settledKey]);

    // A new search or filters start again from the first page.
    const changeView = (next) => {
        const changed =
            filterValue(next, 'status') !== status || filterValue(next, 'type') !== type || (next.search || '') !== search;
        setView(changed ? { ...next, page: 1 } : next);
    };

    // Retry items one by one, then reload.
    const runRetry = async (ids) => {
        setNotice(null);
        setProgress({ done: 0, total: ids.length });

        const tally = await retryEach(ids, retryOne, (done, all) => setProgress({ done, total: all }));

        setProgress(null);
        setNotice({ status: tally.failed || tally.error ? 'warning' : 'success', text: tallyText(tally) });
        setReload((n) => n + 1);
        if (tally.synced) {
            onSynced?.();
        }
    };

    const retryAll = async () => {
        try {
            const res = await apiFetch({ path: `${SYNC_QUEUE_PATH}?ids_only=1` });
            await runRetry(res.data.ids || []);
        } catch (err) {
            setNotice({ status: 'error', text: err.message || __('Could not retry the sync queue.', 'atria-connector') });
        }
    };

    const remove = async (ids) => {
        setNotice(null);
        let removed = 0;
        for (const id of ids) {
            try {
                await apiFetch({ path: `${SYNC_QUEUE_PATH}/${id}`, method: 'DELETE' });
                removed += 1;
            } catch (e) {
                // Already gone: nothing to do.
            }
        }
        setNotice({
            status: 'success',
            text: sprintf(
                /* translators: %s: number of items. */
                _n('%s item removed from the sync queue.', '%s items removed from the sync queue.', removed, 'atria-connector'),
                formatNumber(removed)
            ),
        });
        setReload((n) => n + 1);
    };

    const fields = useMemo(
        () => [
            {
                id: 'updated_at',
                label: __('Last tried', 'atria-connector'),
                enableHiding: false,
                enableSorting: false,
                filterBy: false,
                render: ({ item }) => <span className="atria-connector-nowrap">{timeAgo(item.updated_at) || '-'}</span>,
            },
            {
                id: 'type',
                label: __('Type', 'atria-connector'),
                enableSorting: false,
                elements: SYNC_QUEUE_TYPES.map(({ value, label }) => ({ value, label })),
                filterBy: { operators: ['is'] },
                render: ({ item }) => {
                    const typeInfo = SYNC_QUEUE_TYPES.find((t) => t.value === item.type);
                    const category = SYNC_CATEGORIES.find((c) => c.key === typeInfo?.category);
                    return (
                        <span className="atria-connector-nowrap">
                            {category && <i className="atria-connector-swatch" style={{ background: category.color }} />}{' '}
                            {typeInfo ? typeInfo.label : item.type}
                        </span>
                    );
                },
            },
            {
                id: 'reference',
                label: __('Reference', 'atria-connector'),
                enableSorting: false,
                filterBy: false,
                render: ({ item }) => {
                    const text = 'order' === item.type ? `#${item.reference}` : item.reference;
                    return item.edit_url ? (
                        <a className="atria-connector-num" href={item.edit_url}>
                            {text}
                        </a>
                    ) : (
                        <b className="atria-connector-num">{text}</b>
                    );
                },
            },
            {
                id: 'status',
                label: __('Status', 'atria-connector'),
                enableSorting: false,
                elements: SYNC_QUEUE_STATUSES,
                filterBy: { operators: ['is'] },
                render: ({ item }) => {
                    const statusInfo = SYNC_QUEUE_STATUSES.find((s) => s.value === item.status);
                    return (
                        <span className="atria-connector-queue-status">
                            <span className={`atria-connector-badge is-${item.status}`}>
                                {statusInfo ? statusInfo.label : item.status}
                            </span>
                            {'retrying' === item.status && item.next_retry_at && (
                                <small className="atria-connector-muted">
                                    {sprintf(
                                        /* translators: %s: when, e.g. in 5 minutes. */
                                        __('Next try %s', 'atria-connector'),
                                        timeUntil(item.next_retry_at)
                                    )}
                                </small>
                            )}
                        </span>
                    );
                },
            },
            {
                id: 'attempts',
                label: __('Attempts', 'atria-connector'),
                type: 'integer',
                enableSorting: false,
                filterBy: false,
                render: ({ item }) => formatNumber(item.attempts),
            },
            {
                id: 'last_error',
                label: __('Last error', 'atria-connector'),
                enableSorting: false,
                filterBy: false,
                render: ({ item }) => (
                    <span className="atria-connector-log-message">
                        <span className="atria-connector-text-failed">{item.last_error || '-'}</span>
                        {item.last_code > 0 && (
                            <small className="atria-connector-muted">
                                {sprintf(
                                    /* translators: %s: HTTP status code. */
                                    __('HTTP %s', 'atria-connector'),
                                    item.last_code
                                )}
                            </small>
                        )}
                    </span>
                ),
            },
        ],
        []
    );

    const actions = useMemo(
        () => [
            {
                id: 'retry',
                label: __('Retry', 'atria-connector'),
                supportsBulk: true,
                disabled: busy || !connected,
                callback: (selected) => setConfirm({ kind: 'retry', items: selected }),
            },
            {
                id: 'remove',
                label: __('Remove', 'atria-connector'),
                isDestructive: true,
                supportsBulk: true,
                callback: (selected) => setConfirm({ kind: 'remove', items: selected }),
            },
        ],
        [busy, connected]
    );

    const getItemId = useCallback((item) => String(item.id), []);

    // The confirm popup for the pending action.
    const confirmProps = () => {
        if (!confirm) {
            return null;
        }
        const billingNote = __('Each item that syncs counts towards your billing usage for this period.', 'atria-connector');

        if ('retry-all' === confirm.kind) {
            return {
                title: __('Retry everything in the sync queue?', 'atria-connector'),
                message: __('Each item is sent to Atria again, one after another. Keep this tab open until it finishes.', 'atria-connector'),
                billingNote,
                summary: [{ label: __('Items', 'atria-connector'), value: formatNumber(confirm.count) }],
                confirmLabel: __('Yes, retry all', 'atria-connector'),
                onConfirm: retryAll,
            };
        }

        const counts = queueTypeCounts(confirm.items);
        const summary = [
            { label: __('Orders', 'atria-connector'), value: formatNumber(counts.order) },
            { label: __('Customers', 'atria-connector'), value: formatNumber(counts.customer) },
        ];
        const ids = confirm.items.map(({ id }) => id);

        if ('remove' === confirm.kind) {
            return {
                title: __('Remove from the sync queue?', 'atria-connector'),
                message: __("They won't be sent to Atria again. This can't be undone.", 'atria-connector'),
                summary,
                confirmLabel: __('Yes, remove', 'atria-connector'),
                destructive: true,
                onConfirm: () => remove(ids),
            };
        }

        return {
            title: __('Retry now?', 'atria-connector'),
            message: __('These are sent to Atria again now. Keep this tab open until it finishes.', 'atria-connector'),
            billingNote,
            summary,
            confirmLabel: __('Yes, retry now', 'atria-connector'),
            onConfirm: () => runRetry(ids),
        };
    };

    const modal = confirmProps();
    // Keep the table (and its search box) up while searching or filtering, even with no matches.
    const queued = total > 0 || status || type || search;

    return (
        <>
            {error && (
                <Notice status="error" isDismissible={false} className="atria-connector-notice mb-4">
                    {error}
                </Notice>
            )}

            {busy && (
                <Notice status="warning" isDismissible={false} className="atria-connector-notice mb-4">
                    {sprintf(
                        /* translators: 1: items retried so far, 2: all items. */
                        __('Retrying %1$s of %2$s. Keep this tab open until it finishes.', 'atria-connector'),
                        formatNumber(progress.done + 1 > progress.total ? progress.total : progress.done + 1),
                        formatNumber(progress.total)
                    )}
                </Notice>
            )}

            {notice && !busy && (
                <Notice status={notice.status} onRemove={() => setNotice(null)} className="atria-connector-notice mb-4">
                    {notice.text}
                </Notice>
            )}

            {queued ? (
                <>
                    <div className="flex items-center justify-between gap-4 flex-wrap mb-4">
                        <p className="atria-connector-muted">
                            {__(
                                'Retried automatically after 5 minutes, 30 minutes, 2 hours, 6 hours and 24 hours. Items that need attention are only sent again when you retry them.',
                                'atria-connector'
                            )}
                        </p>
                        <Button
                            className="atria-connector-btn"
                            disabled={busy || !connected || 0 === total}
                            onClick={() => setConfirm({ kind: 'retry-all', count: total })}
                        >
                            {__('Retry all', 'atria-connector')}
                        </Button>
                    </div>
                    <div className="atria-connector-dataviews has-filters">
                        <DataViews
                            data={items}
                            fields={fields}
                            view={view}
                            onChangeView={changeView}
                            actions={actions}
                            paginationInfo={{ totalItems: total, totalPages: Math.max(1, Math.ceil(total / view.perPage)) }}
                            getItemId={getItemId}
                            isLoading={loading}
                            searchLabel={__('Search order number, email or error', 'atria-connector')}
                            defaultLayouts={{ table: {} }}
                            empty={
                                <p className="atria-connector-empty">
                                    {search
                                        ? __('Nothing matches this search.', 'atria-connector')
                                        : __('Nothing matches these filters.', 'atria-connector')}
                                </p>
                            }
                        />
                    </div>
                </>
            ) : (
                !loading && (
                    <p className="atria-connector-empty">
                        {__(
                            "Nothing waiting. Orders and customers that can't be sent to Atria show here and are retried automatically.",
                            'atria-connector'
                        )}
                    </p>
                )
            )}

            {modal && <ConfirmModal {...modal} onCancel={() => setConfirm(null)} />}
        </>
    );
};

export default SyncQueue;
