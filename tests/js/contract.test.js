/**
 * The React app and the PHP routes must agree on the values they pass to each other.
 * These read the PHP constants straight from the source file, so a change on one side only fails here.
 */
import { readFileSync } from 'fs';
import { join } from 'path';

import {
    BULK_SYNC_MODES,
    BULK_SYNC_FIELDS,
    BULK_SYNC_DEFAULTS,
    SYNC_LOG_ENTITIES,
    SYNC_LOG_ACTIONS,
    SYNC_LOG_STATUSES,
    SYNC_LOG_VIEW,
    ATRIA_ENVIRONMENTS,
} from '../../src/admin/components/Constants';

const php = readFileSync(join(__dirname, '../../includes/class-atria-connector-supabase.php'), 'utf8');

// The quoted values of a PHP class constant array, e.g. const NAME = array( 'a', 'b' );
const phpArray = (name) => {
    const match = php.match(new RegExp(`const ${name}\\s*=\\s*array\\(([\\s\\S]*?)\\);`));
    if (!match) {
        throw new Error(`PHP constant ${name} not found`);
    }
    return [...match[1].matchAll(/'([^']*)'/g)].map((m) => m[1]);
};

const phpNumber = (name) => Number(php.match(new RegExp(`const ${name}\\s*=\\s*(\\d+)`))[1]);

test('bulk sync modes match', () => {
    expect(BULK_SYNC_MODES.map(({ value }) => value)).toEqual(phpArray('BULK_SYNC_MODES'));
});

test('bulk sync fields match, in the same order', () => {
    expect(BULK_SYNC_FIELDS.map(({ key }) => key)).toEqual(phpArray('BULK_SYNC_FIELDS'));
});

test('the default batch size is within the PHP maximum', () => {
    expect(BULK_SYNC_DEFAULTS.batch_size).toBeLessThanOrEqual(phpNumber('BULK_SYNC_MAX_BATCH'));
});

test('sync log entities match', () => {
    expect(SYNC_LOG_ENTITIES.map(({ value }) => value)).toEqual(phpArray('LOG_ENTITIES'));
});

test('sync log actions match', () => {
    expect(SYNC_LOG_ACTIONS.map(({ value }) => value)).toEqual(phpArray('LOG_ACTIONS'));
});

test('sync log statuses match', () => {
    expect(SYNC_LOG_STATUSES.map(({ value }) => value)).toEqual(phpArray('LOG_STATUSES'));
});

test('the log page size fits under the API maximum (the route asks for one extra row)', () => {
    expect(SYNC_LOG_VIEW.perPage + 1).toBeLessThanOrEqual(phpNumber('LOGS_MAX_LIMIT'));
});

test('environments match', () => {
    expect(ATRIA_ENVIRONMENTS.map(({ value }) => value)).toEqual(phpArray('ENVIRONMENTS'));
});
