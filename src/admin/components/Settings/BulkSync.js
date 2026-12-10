import { __, _n, sprintf } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { Button, Card, CardBody, Notice, RadioControl, ToggleControl, Spinner } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';

import {
    BULK_SYNC_PATH,
    BULK_SYNC_MODES,
    BULK_SYNC_FIELDS,
    BULK_SYNC_DEFAULTS,
    BULK_SYNC_RESULT_STATS,
    BULK_SYNC_MAX_PAGES,
} from '../Constants';
import { formatNumber } from '../SyncActivity/utils';
import {
    allFields,
    enabledFieldKeys,
    errorText,
    emptyBulkSyncTotals,
    runBulkSync,
} from './utils';
import Skeleton from '../components/Skeleton';
import FieldTooltip from '../components/FieldTooltip';
import ConfirmModal from '../components/ConfirmModal';
import useLeaveWarning from '../../hooks/useLeaveWarning';

// The heading above the result: progress while running, then how it ended, in products fetched from Atria.
const resultHeading = (result) => {
    const products = formatNumber(result.fetched);

    switch (result.status) {
        case 'running':
            return sprintf(
                /* translators: %s: number of products fetched from Atria so far. */
                _n('Syncing · %s product so far', 'Syncing · %s products so far', result.fetched, 'atria-connector'),
                products
            );
        case 'stopped':
            return sprintf(
                /* translators: 1: number of products fetched from Atria, 2: time the sync stopped. */
                _n('Stopped at the sync limit after %1$s product · %2$s', 'Stopped at the sync limit after %1$s products · %2$s', result.fetched, 'atria-connector'),
                products,
                result.finishedAt.toLocaleTimeString()
            );
        case 'failed':
            return sprintf(
                /* translators: 1: number of products fetched before the error, 2: time it failed. */
                _n('Synced %1$s product before the error · %2$s', 'Synced %1$s products before the error · %2$s', result.fetched, 'atria-connector'),
                products,
                result.finishedAt.toLocaleTimeString()
            );
        default:
            return sprintf(
                /* translators: 1: number of products fetched from Atria, 2: time the sync finished. */
                _n('Finished · %1$s product · %2$s', 'Finished · %1$s products · %2$s', result.fetched, 'atria-connector'),
                products,
                result.finishedAt.toLocaleTimeString()
            );
    }
};

const BulkSync = ({ loading, connected, showSuccess, showError }) => {
    const [mode, setMode] = useState(BULK_SYNC_DEFAULTS.mode);
    const [isEcommerce, setIsEcommerce] = useState(BULK_SYNC_DEFAULTS.is_ecommerce);
    const [manageStock, setManageStock] = useState(BULK_SYNC_DEFAULTS.manage_stock);
    const [fields, setFields] = useState(BULK_SYNC_DEFAULTS.fields);
    const [syncing, setSyncing] = useState(false);
    const [result, setResult] = useState(null);
    const [requestError, setRequestError] = useState('');
    const [confirming, setConfirming] = useState(false);

    // Leaving the page stops the sync (the next batch is never asked for), so ask first while it runs.
    useLeaveWarning(syncing);

    const toggleField = (key) => setFields((current) => ({ ...current, [key]: !current[key] }));
    const setAllFields = (value) => setFields(allFields(value));

    const enabledFields = enabledFieldKeys(fields, manageStock);
    const canSync = connected && enabledFields.length > 0 && !syncing;

    // Run the bulk sync: the API syncs one page of batch_size products per request,
    // so ask for the next page until it says done, adding up the counts as we go.
    const handleSync = async () => {
        setSyncing(true);
        setRequestError('');

        setResult({ ...emptyBulkSyncTotals(), status: 'running' });

        const { totals, status, error } = await runBulkSync({
            skip: BULK_SYNC_DEFAULTS.skip,
            maxPages: BULK_SYNC_MAX_PAGES,
            onPage: (soFar) => setResult({ ...soFar, status: 'running' }),
            send: async (skip) => {
                const res = await apiFetch({
                    path: BULK_SYNC_PATH,
                    method: 'POST',
                    data: {
                        mode,
                        batch_size: BULK_SYNC_DEFAULTS.batch_size,
                        skip,
                        is_ecommerce: isEcommerce,
                        manage_stock: manageStock,
                        fields: enabledFields,
                    },
                });
                return res?.data;
            },
        });

        // Failing on the first page means nothing synced: show only the error.
        setResult('failed' === status && 0 === totals.pages ? null : { ...totals, status, finishedAt: new Date() });
        setSyncing(false);

        if ('failed' === status) {
            // A page failed (e.g. sync is off, or Atria rejected it): what synced before it is kept.
            const message = error?.message || __('Bulk sync failed. Please try again.', 'atria-connector');
            setRequestError(message);
            showError(message);
        }

        if ('done' === status && totals.failed > 0) {
            showError(
                sprintf(
                    /* translators: %s: number of items that failed. */
                    _n('Bulk sync finished with %s failed item.', 'Bulk sync finished with %s failed items.', totals.failed, 'atria-connector'),
                    totals.failed
                )
            );
        } else if ('done' === status) {
            showSuccess(__('Bulk sync finished.', 'atria-connector'));
        } else if ('stopped' === status) {
            // Only when the API never said done within BULK_SYNC_MAX_PAGES pages.
            showError(__('Bulk sync stopped at the sync limit. Products already synced are kept.', 'atria-connector'));
        }
    };

    const heading = (
        <>
            <h2 className="atria-connector-h2">{__('Bulk sync settings', 'atria-connector')}</h2>
            <p className="atria-connector-muted mb-6">
                {__('Pull products from Atria into WooCommerce.', 'atria-connector')}
            </p>
        </>
    );

    // Placeholders while the connection status loads.
    if (loading) {
        return (
            <Card className="atria-connector-card">
                <CardBody>
                    {heading}
                    <Skeleton className="atria-connector-skeleton-line w-[80px]" />
                    <Skeleton className="h-[72px] max-w-md mb-6" />
                    <Skeleton className="atria-connector-skeleton-line w-[80px]" />
                    <Skeleton className="h-[40px] max-w-md mb-6" />
                    <Skeleton className="atria-connector-skeleton-line w-[80px]" />
                    <Skeleton className="h-[120px] mb-6" />
                    <div className="atria-connector-card-foot justify-end">
                        <Skeleton className="h-[40px] w-[100px] mb-0" />
                    </div>
                </CardBody>
            </Card>
        );
    }

    return (
        <Card className="atria-connector-card">
            <CardBody>
                {heading}

                {!connected && (
                    <p className="atria-connector-placeholder mb-6">
                        {__('Connect the site above before running a bulk sync.', 'atria-connector')}
                    </p>
                )}

                {/* Sync mode */}
                <div className="mb-6">
                    <p className="atria-connector-label">{__('Sync mode', 'atria-connector')}</p>
                    <RadioControl
                        label={__('Sync mode', 'atria-connector')}
                        selected={mode}
                        options={BULK_SYNC_MODES}
                        onChange={setMode}
                    />
                </div>

                {/* Which Atria products */}
                <div className="mb-6">
                    <p className="atria-connector-label">{__('Products', 'atria-connector')}</p>
                    <ToggleControl
                        __nextHasNoMarginBottom
                        label={__('Sync only "Send to E-commerce" products', 'atria-connector')}
                        checked={isEcommerce}
                        onChange={setIsEcommerce}
                    />
                    <div className="mt-3">
                        <ToggleControl
                            __nextHasNoMarginBottom
                            label={__('Allow managing stock', 'atria-connector')}
                            checked={manageStock}
                            onChange={setManageStock}
                        />
                    </div>
                </div>

                {/* Fields to sync */}
                <div className="mb-6">
                    <div className="flex items-center justify-between gap-4 flex-wrap mb-1">
                        <p className="atria-connector-label">{__('Sync fields', 'atria-connector')}</p>
                        <div className="flex gap-2">
                            <Button className="atria-connector-btn" onClick={() => setAllFields(true)}>
                                {__('Turn all on', 'atria-connector')}
                            </Button>
                            <Button className="atria-connector-btn" onClick={() => setAllFields(false)}>
                                {__('Turn all off', 'atria-connector')}
                            </Button>
                        </div>
                    </div>
                    <p className="atria-connector-muted mb-4">
                        {__('Fields that are off are left as they are in WooCommerce.', 'atria-connector')}
                    </p>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-3">
                        {BULK_SYNC_FIELDS.map(({ key, label, tooltip, needsManageStock }) => {
                            // Stock quantity is locked off until "Allow managing stock" is on.
                            const locked = needsManageStock && !manageStock;

                            return (
                                <ToggleControl
                                    key={key}
                                    __nextHasNoMarginBottom
                                    label={
                                        <>
                                            {label}
                                            <FieldTooltip text={tooltip} />
                                        </>
                                    }
                                    checked={!locked && Boolean(fields[key])}
                                    disabled={locked}
                                    onChange={() => toggleField(key)}
                                />
                            );
                        })}
                    </div>
                </div>

                {/* While syncing: keep the page open */}
                {syncing && (
                    <Notice status="warning" isDismissible={false} className="atria-connector-notice mb-6">
                        {__('Syncing products from Atria. Keep this tab open until it finishes: closing it or going elsewhere stops the sync.', 'atria-connector')}
                    </Notice>
                )}

                {/* Result of the last run */}
                {result && (
                    <div className="mb-6">
                        <p className="atria-connector-label">{resultHeading(result)}</p>
                        <div className="atria-connector-result">
                            {BULK_SYNC_RESULT_STATS.map(({ key, label }) => (
                                <div
                                    key={key}
                                    className={`atria-connector-result-stat${'failed' === key && result.failed > 0 ? ' is-failed' : ''}`}
                                >
                                    <p className="atria-connector-eyebrow">
                                        {'failed' === key && <span className="atria-connector-swatch atria-connector-swatch-bad" />}
                                        {label}
                                    </p>
                                    <p className="atria-connector-result-value">{formatNumber(result[key])}</p>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {/* Errors from the last run (items that failed) */}
                {result && result.errors.length > 0 && (
                    <div className="atria-connector-sync-errors mb-6">
                        <p className="atria-connector-label">
                            <span className="atria-connector-swatch atria-connector-swatch-bad" />{' '}
                            {sprintf(
                                /* translators: %s: number of items that failed. */
                                _n('%s item failed', '%s items failed', result.failed, 'atria-connector'),
                                result.failed
                            )}
                        </p>
                        <ul>
                            {result.errors.map((error, index) => (
                                <li key={index}>{errorText(error)}</li>
                            ))}
                        </ul>
                    </div>
                )}

                {/* A page request failed: the sync stopped there, earlier pages are kept */}
                {requestError && (
                    <div className="atria-connector-sync-errors mb-6">
                        <p className="atria-connector-label">
                            <span className="atria-connector-swatch atria-connector-swatch-bad" />{' '}
                            {__('Bulk sync failed', 'atria-connector')}
                        </p>
                        <p className="atria-connector-text-failed">{requestError}</p>
                    </div>
                )}

                {/* Footer: sync now */}
                <div className="atria-connector-card-foot">
                    <span className="atria-connector-muted">
                        {enabledFields.length
                            ? null
                            : __('Turn on at least one field to sync.', 'atria-connector')}
                    </span>
                    <Button
                        variant="primary"
                        disabled={!canSync}
                        onClick={() => setConfirming(true)}
                        className="atria-connector-button flex items-center gap-2"
                    >
                        {syncing ? __('Syncing...', 'atria-connector') : __('Sync now', 'atria-connector')}
                        {syncing && <Spinner style={{ width: 16, height: 16, margin: 0 }} />}
                    </Button>
                </div>

                {/* Confirm before syncing: it can't be undone and counts towards billing */}
                {confirming && (
                    <ConfirmModal
                        title={__('Run bulk sync?', 'atria-connector')}
                        message={__(
                            "This writes product data from Atria into WooCommerce. It can't be undone: changed products keep the new values.",
                            'atria-connector'
                        )}
                        billingNote={__('Every product synced counts towards your billing usage for this period.', 'atria-connector')}
                        summary={[
                            {
                                label: __('Sync mode', 'atria-connector'),
                                value: BULK_SYNC_MODES.find(({ value }) => value === mode)?.label,
                            },
                            {
                                label: __('Products', 'atria-connector'),
                                value: isEcommerce
                                    ? __('Only "Send to E-commerce" products', 'atria-connector')
                                    : __('All products', 'atria-connector'),
                            },
                            {
                                label: __('Allow managing stock', 'atria-connector'),
                                value: manageStock ? __('Yes', 'atria-connector') : __('No', 'atria-connector'),
                            },
                            {
                                label: __('Fields', 'atria-connector'),
                                value: sprintf(
                                    /* translators: 1: fields turned on, 2: all fields. */
                                    __('%1$s of %2$s', 'atria-connector'),
                                    formatNumber(enabledFields.length),
                                    formatNumber(BULK_SYNC_FIELDS.length)
                                ),
                            },
                        ]}
                        confirmLabel={__('Yes, sync now', 'atria-connector')}
                        onConfirm={handleSync}
                        onCancel={() => setConfirming(false)}
                    />
                )}
            </CardBody>
        </Card>
    );
};

export default BulkSync;
