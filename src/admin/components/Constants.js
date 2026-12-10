import { __ } from '@wordpress/i18n';

// REST routes.
export const CONNECTION_PATH = '/atria-connector/v1/connection';
export const SYNC_ACTIVITY_PATH = '/atria-connector/v1/sync-activity';
export const BULK_SYNC_PATH = '/atria-connector/v1/bulk-sync';
export const SYNC_LOGS_PATH = '/atria-connector/v1/logs';
export const SYNC_QUEUE_PATH = '/atria-connector/v1/sync-queue';

// Atria environments, matching the environment value in the store settings.
export const ATRIA_ENVIRONMENTS = [
    { value: 'sandbox', label: __('Sandbox', 'atria-connector') },
    { value: 'production', label: __('Production', 'atria-connector') },
];

// Wait after the last key before a search or text filter is sent, so typing doesn't call the API on every key.
export const SEARCH_DEBOUNCE_MS = 400;

// Admin pages.
export const SETTINGS_PAGE_URL = 'admin.php?page=atria-connector';

// Bulk product sync modes.
export const BULK_SYNC_MODES = [
    { value: 'create', label: __('Create new products only', 'atria-connector') },
    { value: 'update', label: __('Update existing products only', 'atria-connector') },
    { value: 'create_update', label: __('Create new products and update existing products', 'atria-connector') },
];

// Product fields a bulk sync can write.
export const BULK_SYNC_FIELDS = [
    { key: 'name', label: __('Product Name', 'atria-connector') },
    { key: 'regular_price', label: __('Regular Price', 'atria-connector') },
    { key: 'sale_price', label: __('Sale Price', 'atria-connector') },
    { key: 'category', label: __('Product Category', 'atria-connector') },
    { key: 'tag', label: __('Product Tag', 'atria-connector') },
    { key: 'short_description', label: __('Product Short Description', 'atria-connector') },
    { key: 'long_description', label: __('Product Long Description', 'atria-connector') },
    { key: 'country_of_origin', label: __('Country Origin', 'atria-connector') },
    { key: 'ingredients', label: __('Ingredients', 'atria-connector') },
    { key: 'storage', label: __('Storage', 'atria-connector') },
    { key: 'image', label: __('Product Image', 'atria-connector') },
    { key: 'status', label: __('Product Status / Visibility / Stock Status', 'atria-connector') },
    {
        key: 'stock_quantity',
        label: __('Stock Quantity', 'atria-connector'),
        // Only synced while "Allow managing stock" is on.
        needsManageStock: true,
        tooltip: __('Turn on "Allow managing stock" to sync the stock quantity.', 'atria-connector'),
    },
    { key: '_uom', label: __('Unit of Measure (UoM)', 'atria-connector') },
    { key: '_unit_weight_in_kg', label: __('Unit weight (kg)', 'atria-connector') },
];

// The API syncs one page of batch_size products per request, so the page asks for page after page until done.
// This stops a sync that never reports done (e.g. 1000 pages of 20 = 20,000 products).
export const BULK_SYNC_MAX_PAGES = 1000;

// Counts shown in the bulk sync result, matching the keys in the API response.
export const BULK_SYNC_RESULT_STATS = [
    { key: 'fetched', label: __('Fetched', 'atria-connector') },
    { key: 'created', label: __('Created', 'atria-connector') },
    { key: 'updated', label: __('Updated', 'atria-connector') },
    { key: 'skipped', label: __('Skipped', 'atria-connector') },
    { key: 'failed', label: __('Failed', 'atria-connector') },
];

// Bulk sync defaults: only "Send to E-commerce" products, stock management not allowed, every field on.
export const BULK_SYNC_DEFAULTS = {
    mode: 'create_update',
    batch_size: 20,
    skip: 0,
    is_ecommerce: true,
    manage_stock: false,
    fields: BULK_SYNC_FIELDS.reduce((acc, { key }) => ({ ...acc, [key]: true }), {}),
};

// Sync event categories, matching the {key}_synced and {key}_failed counts from the API.
export const SYNC_CATEGORIES = [
    {
        key: 'products',
        label: __('Products', 'atria-connector'),
        description: __('Product creates and updates', 'atria-connector'),
        color: '#7038e2',
    },
    {
        key: 'customers',
        label: __('Customers', 'atria-connector'),
        description: __('Customer records', 'atria-connector'),
        // Used instead when the loyalty program is on.
        loyaltyDescription: __('Customer records and loyalty sign-ups', 'atria-connector'),
        color: '#1a9a8b',
    },
    {
        key: 'orders',
        label: __('Orders', 'atria-connector'),
        description: __('Orders sent to Atria as transactions', 'atria-connector'),
        color: '#e08a1e',
    },
];

/**
 * Plan tiers.
 */
// Billing plans, used only when the API sends none (the account's "price"). The last plan has no limit.
export const SYNC_PLANS = [
    { key: 'starter', name: __('Starter', 'atria-connector'), limit: 1000, price: 99 },
    { key: 'growth', name: __('Growth', 'atria-connector'), limit: 2500, price: 149 },
    { key: 'scale', name: __('Scale', 'atria-connector'), limit: 5000, price: 249 },
    { key: 'enterprise', name: __('Enterprise', 'atria-connector'), limit: null, price: 499 },
];

// Currency the plan prices are in.
export const SYNC_CURRENCY = 'AUD';

// Days of activity in the billing period before a forecast is shown.
export const SYNC_FORECAST_MIN_DAYS = 2;

// Activity chart ranges. 
// days: null = all time, or the current billing period (a UTC calendar month) for 'period'.
export const SYNC_RANGES = [
    { key: 'period', label: __('Period', 'atria-connector'), days: null },
    { key: '7d', label: __('7 days', 'atria-connector'), days: 7 },
    { key: '30d', label: __('30 days', 'atria-connector'), days: 30 },
    { key: 'all', label: __('All time', 'atria-connector'), days: null },
];

export const DEFAULT_SYNC_RANGE = '30d';

// Ranges longer than this many days are charted by month.
export const SYNC_MONTHLY_AFTER_DAYS = 92;

// Accordions on the sync activity page, and which start open.
export const SYNC_ACCORDIONS_DEFAULT = {
    types: true,
    daily: false,
    queue: true,
    log: false,
    history: false,
};

// Browser storage key for the accordions' open state.
export const SYNC_ACCORDIONS_STORAGE_KEY = 'atriaConnectorSyncAccordions';

// Sync log filters, matching the entity and status values the API accepts.
// category links an entity to its SYNC_CATEGORIES colour.
export const SYNC_LOG_ENTITIES = [
    { value: 'product', label: __('Product', 'atria-connector'), category: 'products' },
    { value: 'customer', label: __('Customer', 'atria-connector'), category: 'customers' },
    { value: 'order', label: __('Order', 'atria-connector'), category: 'orders' },
];

// Sync log actions, matching the API's "type" filter. The API sends the values in lowercase; these are the labels shown.
export const SYNC_LOG_ACTIONS = [
    { value: 'create', label: __('Create', 'atria-connector') },
    { value: 'update', label: __('Update', 'atria-connector') },
    { value: 'points', label: __('Points', 'atria-connector') },
];

export const SYNC_LOG_STATUSES = [
    { value: 'success', label: __('Success', 'atria-connector') },
    { value: 'failed', label: __('Failed', 'atria-connector') },
    { value: 'skipped', label: __('Skipped', 'atria-connector') },
];

// DataViews view for the sync log table. Rows come newest first from the API, one page at a time.
export const SYNC_LOG_VIEW = {
    type: 'table',
    search: '',
    page: 1,
    perPage: 20,
    filters: [],
    fields: ['created_at', 'entity', 'action', 'status', 'reference', 'http_status', 'details', 'attempt'],
    layout: {
        styles: {
            // Details (message and payload) take the spare width, so long errors wrap less.
            details: { width: '40%', minWidth: 320 },
        },
    },
};

// Sync queue: what this store couldn't send to Atria, retried on a schedule.
// Statuses and types match the sync queue on the server. category links a type to its SYNC_CATEGORIES colour.
export const SYNC_QUEUE_STATUSES = [
    { value: 'retrying', label: __('Retrying', 'atria-connector') },
    { value: 'attention', label: __('Needs attention', 'atria-connector') },
];

export const SYNC_QUEUE_TYPES = [
    { value: 'order', label: __('Order', 'atria-connector'), category: 'orders' },
    { value: 'customer', label: __('Customer', 'atria-connector'), category: 'customers' },
];

// DataViews view for the sync queue table: latest change first, paged on the server.
export const SYNC_QUEUE_VIEW = {
    type: 'table',
    search: '',
    page: 1,
    perPage: 20,
    filters: [],
    fields: ['updated_at', 'type', 'reference', 'status', 'attempts', 'last_error'],
    layout: {
        styles: {
            last_error: { width: '40%', minWidth: 280 },
        },
    },
};

// DataViews view for the event types table.
export const SYNC_EVENT_TYPES_VIEW = {
    type: 'table',
    search: '',
    page: 1,
    perPage: 10,
    sort: {
        field: 'total',
        direction: 'desc',
    },
    filters: [],
    fields: ['label', 'synced', 'failed', 'total', 'share'],
};

// DataViews view for the daily breakdown table.
export const SYNC_DAILY_VIEW = {
    type: 'table',
    search: '',
    page: 1,
    perPage: 10,
    sort: {
        field: 'date',
        direction: 'desc',
    },
    filters: [],
    fields: ['date', ...SYNC_CATEGORIES.map(({ key }) => key), 'failed', 'total'],
};

// DataViews view for the billing history table.
export const SYNC_HISTORY_VIEW = {
    type: 'table',
    search: '',
    page: 1,
    perPage: 12,
    sort: {
        field: 'period',
        direction: 'desc',
    },
    filters: [],
    fields: ['period', 'billable', 'failed', 'plan', 'price'],
};
