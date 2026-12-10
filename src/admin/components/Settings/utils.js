import { BULK_SYNC_FIELDS, BULK_SYNC_RESULT_STATS } from '../Constants';

// Turn every field on or off.
export const allFields = (value) => BULK_SYNC_FIELDS.reduce((acc, { key }) => ({ ...acc, [key]: value }), {});

// The keys of the fields that are on, in the API's order. Stock quantity only counts while managing stock is allowed.
export const enabledFieldKeys = (fields, manageStock = true) =>
    BULK_SYNC_FIELDS.filter(({ key, needsManageStock }) => fields?.[key] && (manageStock || !needsManageStock)).map(
        ({ key }) => key
    );

// One item error as text: "SKU - message" when the error is an object, the text itself when it's a string.
export const errorText = (error) => {
    if ('string' === typeof error) {
        return error;
    }
    const reference = error?.sku || error?.code || error?.id || error?.reference || error?.item;
    const message = error?.message || error?.error;
    if (message) {
        return reference ? `${reference} - ${message}` : String(message);
    }
    return JSON.stringify(error);
};

// The bulk sync result from the API response data: every count as a number, plus the item errors.
// The response is 200 even when some items fail, so failed and errors are read here.
export const bulkSyncResult = (data) => ({
    ...BULK_SYNC_RESULT_STATS.reduce((acc, { key }) => ({ ...acc, [key]: Number(data?.[key]) || 0 }), {}),
    errors: Array.isArray(data?.errors) ? data.errors : [],
});

// Running totals before the first page.
export const emptyBulkSyncTotals = () => ({ ...bulkSyncResult({}), pages: 0 });

// Add one page's response to the running totals: counts add up, errors are kept from every page.
export const addBulkSyncPage = (totals, data) => {
    const page = bulkSyncResult(data);

    return {
        ...BULK_SYNC_RESULT_STATS.reduce((acc, { key }) => ({ ...acc, [key]: totals[key] + page[key] }), {}),
        errors: [...totals.errors, ...page.errors],
        pages: totals.pages + 1,
    };
};

/**
 * Where the next page starts, or null when the sync is finished.
 * Finished when the API says done, or when the next page would not move forward
 * (no next_skip, or one that isn't past this page), so a bad response can never loop forever.
 */
export const bulkSyncNextSkip = (skip, data) => {
    if (true === data?.done) {
        return null;
    }
    const next = Number(data?.next_skip);
    return Number.isInteger(next) && next > skip ? next : null;
};

/**
 * Run a bulk sync page by page until the API says done.
 *
 * @param {Object}   args
 * @param {Function} args.send        Sends one page: (skip) => Promise of the response data.
 * @param {number}   args.skip        Where the first page starts.
 * @param {number}   args.maxPages    Stop after this many pages, whatever the API says.
 * @param {Function} args.onPage      Called with the running totals after each page that isn't the last.
 * @return {Promise<{totals: Object, status: string, error?: Error}>} status is done, stopped (page limit) or failed.
 *         On failed, totals hold the pages that synced before the error.
 */
export const runBulkSync = async ({ send, skip = 0, maxPages = Infinity, onPage = () => {} }) => {
    let totals = emptyBulkSyncTotals();
    let current = skip;

    try {
        while (true) {
            const data = await send(current);
            totals = addBulkSyncPage(totals, data);

            const next = bulkSyncNextSkip(current, data);
            if (null === next) {
                return { totals, status: 'done' };
            }
            if (totals.pages >= maxPages) {
                return { totals, status: 'stopped' };
            }

            current = next;
            onPage(totals);
        }
    } catch (error) {
        return { totals, status: 'failed', error };
    }
};
