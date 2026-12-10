/**
 * Bulk sync result handling, the event log's query and paging, and the connection badge.
 */
import { renderToString } from '@wordpress/element';

import { allFields, enabledFieldKeys, errorText, bulkSyncResult } from '../../src/admin/components/Settings/utils';
import { logFilterValue, logsQuery, logSearchState, logPagination, payloadJson } from '../../src/admin/components/SyncActivity/utils';
import { BULK_SYNC_FIELDS, BULK_SYNC_DEFAULTS, SYNC_LOG_VIEW } from '../../src/admin/components/Constants';
import ConnectionBadge from '../../src/admin/components/components/ConnectionBadge';

/* ---------- Bulk sync ---------- */

describe('bulk sync fields', () => {
    test('every field is on by default', () => {
        expect(enabledFieldKeys(BULK_SYNC_DEFAULTS.fields)).toEqual(BULK_SYNC_FIELDS.map(({ key }) => key));
    });

    test('stock quantity is left out while managing stock is not allowed', () => {
        expect(enabledFieldKeys({ name: true, stock_quantity: true }, false)).toEqual(['name']);
        expect(enabledFieldKeys({ name: true, stock_quantity: true }, true)).toEqual(['name', 'stock_quantity']);
    });

    test('turn all off, then on', () => {
        expect(enabledFieldKeys(allFields(false))).toEqual([]);
        expect(enabledFieldKeys(allFields(true))).toHaveLength(15);
    });

    test('the fields are sent in the API order, not the order they were turned on', () => {
        expect(enabledFieldKeys({ _uom: true, name: true, image: true, sale_price: false })).toEqual(['name', 'image', '_uom']);
    });

    test('unknown keys are ignored', () => {
        expect(enabledFieldKeys({ password: true })).toEqual([]);
        expect(enabledFieldKeys(undefined)).toEqual([]);
    });

    test('the fixed batch size and skip', () => {
        expect(BULK_SYNC_DEFAULTS).toMatchObject({ mode: 'create_update', batch_size: 20, skip: 0, is_ecommerce: true, manage_stock: false });
    });
});

describe('bulkSyncResult', () => {
    test('reads every count and the errors', () => {
        const errors = [{ sku: 'A1', message: 'Bad price' }];

        expect(bulkSyncResult({ fetched: 3, created: 1, updated: 1, skipped: 0, failed: 1, errors, done: true })).toEqual({
            fetched: 3, created: 1, updated: 1, skipped: 0, failed: 1, errors,
        });
    });

    test('missing, null or text counts are 0, numeric text is read', () => {
        expect(bulkSyncResult({ fetched: '20', created: null, updated: 'x' })).toEqual({
            fetched: 20, created: 0, updated: 0, skipped: 0, failed: 0, errors: [],
        });
    });

    test('an empty or missing response is all zero', () => {
        const empty = { fetched: 0, created: 0, updated: 0, skipped: 0, failed: 0, errors: [] };

        expect(bulkSyncResult(undefined)).toEqual(empty);
        expect(bulkSyncResult({})).toEqual(empty);
    });

    test('errors that are not a list are dropped', () => {
        expect(bulkSyncResult({ failed: 1, errors: 'Bad price' }).errors).toEqual([]);
    });
});

describe('errorText', () => {
    test.each([
        ['a plain string', 'Timeout fetching page', 'Timeout fetching page'],
        ['sku and message', { sku: 'A1', message: 'Bad price' }, 'A1 - Bad price'],
        ['code and error', { code: 'P-9', error: 'Missing image' }, 'P-9 - Missing image'],
        ['id is used as the reference', { id: 42, message: 'Not found' }, '42 - Not found'],
        ['sku wins over id', { sku: 'A1', id: 42, message: 'x' }, 'A1 - x'],
        ['a message with no reference', { message: 'Rate limited' }, 'Rate limited'],
        ['nothing readable: the JSON', { foo: 'bar' }, '{"foo":"bar"}'],
    ])('%s', (_, error, expected) => {
        expect(errorText(error)).toBe(expected);
    });
});

/* ---------- Sync log ---------- */

const view = (overrides = {}) => ({ ...SYNC_LOG_VIEW, ...overrides });
const isFilter = (field, value) => ({ field, operator: 'is', value });

describe('logFilterValue', () => {
    test('the value of an "is" filter', () => {
        expect(logFilterValue(view({ filters: [isFilter('entity', 'order')] }), 'entity')).toBe('order');
    });

    test('other operators and other fields are ignored', () => {
        const v = view({ filters: [{ field: 'entity', operator: 'isNot', value: 'order' }, isFilter('status', 'failed')] });

        expect(logFilterValue(v, 'entity')).toBe('');
    });

    test('no filters', () => {
        expect(logFilterValue(view(), 'status')).toBe('');
        expect(logFilterValue(view({ filters: undefined }), 'status')).toBe('');
    });
});

describe('logsQuery', () => {
    test('the first page', () => {
        expect(logsQuery(view())).toBe('limit=20&offset=0');
    });

    test('page 3 skips the first two pages', () => {
        expect(logsQuery(view({ page: 3 }))).toBe('limit=20&offset=40');
    });

    test('filters are added when set', () => {
        const v = view({ page: 2, perPage: 50, filters: [isFilter('entity', 'product'), isFilter('status', 'failed')] });

        expect(logsQuery(v)).toBe('limit=50&offset=50&entity=product&status=failed');
    });

    test('a page below 1 is treated as the first page', () => {
        expect(logsQuery(view({ page: 0 }))).toBe('limit=20&offset=0');
    });

    test('the action filter, the reference search and the payload search', () => {
        const v = view({
            search: ' #1234 ',
            filters: [isFilter('action', 'update'), { field: 'details', operator: 'contains', value: ' Filled ' }],
        });

        expect(logsQuery(v)).toBe('limit=20&offset=0&action=update&reference=1234&payload=Filled');
    });

    test('spaces are sent as %20, not +, and other characters are encoded', () => {
        const v = view({ search: 'A&B', filters: [{ field: 'details', operator: 'contains', value: 'Not Found' }] });

        expect(logsQuery(v)).toBe('limit=20&offset=0&reference=A%26B&payload=Not%20Found');
    });

    test('a blank search or "contains" is left out', () => {
        expect(logsQuery(view({ search: '  ', filters: [{ field: 'details', operator: 'contains', value: '  ' }] }))).toBe(
            'limit=20&offset=0'
        );
    });
});

describe('logSearchState', () => {
    test('a details "is" filter is not the payload search (only "contains" is)', () => {
        expect(logSearchState(view({ filters: [isFilter('details', 'x')] })).payload).toBe('');
    });

    test('everything empty by default', () => {
        expect(logSearchState(view())).toEqual({ entity: '', status: '', action: '', reference: '', payload: '' });
    });
});

describe('logPagination', () => {
    test('a single short page', () => {
        expect(logPagination(1, 20, 7, false)).toEqual({ totalItems: 7, totalPages: 1 });
    });

    test('a full page with more to come shows a next page', () => {
        expect(logPagination(1, 20, 20, true)).toEqual({ totalItems: 21, totalPages: 2 });
    });

    test('the last page counts the pages before it', () => {
        expect(logPagination(3, 20, 5, false)).toEqual({ totalItems: 45, totalPages: 3 });
    });

    test('no rows at all', () => {
        expect(logPagination(1, 20, 0, false)).toEqual({ totalItems: 0, totalPages: 1 });
    });
});

describe('payloadJson', () => {
    test('an object is the whole payload as pretty JSON', () => {
        expect(payloadJson({ PLUCode: '22' })).toBe('{\n  "PLUCode": "22"\n}');
    });

    test('nested values and lists are all kept', () => {
        const payload = { PLUCode: '22', fields: ['name', 'image'], changes: { stock_quantity: 4, sale_price: null } };

        expect(JSON.parse(payloadJson(payload))).toEqual(payload);
    });

    test.each([
        ['null', null],
        ['missing', undefined],
        ['an empty object', {}],
        ['an empty list', []],
        ['blank text', '   '],
        ['JSON text of an empty object', '{}'],
    ])('nothing to show for %s', (_, payload) => {
        expect(payloadJson(payload)).toBe('');
    });

    test('JSON sent as text is pretty-printed', () => {
        expect(payloadJson('{"PLUCode":"22"}')).toBe('{\n  "PLUCode": "22"\n}');
    });

    test('plain text is shown as it is', () => {
        expect(payloadJson(' Timeout from Atria ')).toBe('Timeout from Atria');
    });

    test('numbers and booleans', () => {
        expect(payloadJson(0)).toBe('0');
        expect(payloadJson(false)).toBe('false');
    });
});

/* ---------- Connection badge ---------- */

describe('ConnectionBadge', () => {
    const text = (props) => renderToString(<ConnectionBadge {...props} />).replace(/<[^>]+>/g, '').replace(/&#x27;/g, "'");

    test.each([
        [{ connected: true, environment: 'sandbox' }, 'Connected to Atria · Sandbox'],
        [{ connected: true, environment: 'production' }, 'Connected to Atria · Production'],
        [{ connected: true, environment: 'staging' }, 'Connected to Atria'], // unknown: no environment shown
        [{ connected: true }, 'Connected to Atria'],
        [{ connected: false, environment: 'sandbox' }, 'Not connected'], // the environment only shows when connected
    ])('%o shows "%s"', (props, expected) => {
        expect(text(props)).toBe(expected);
    });

    test('the pill colour follows the connection', () => {
        expect(renderToString(<ConnectionBadge connected />)).toContain('atria-connector-pill-ok');
        expect(renderToString(<ConnectionBadge connected={false} />)).toContain('atria-connector-pill-off');
    });
});
