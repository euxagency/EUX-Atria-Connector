# Atria Connector tests

Unit tests for the plugin. They run without WordPress, a database or the Atria API, so they are fast
and safe to run any time.

| Suite | Tool | Covers |
|---|---|---|
| `tests/php` | PHPUnit | Connection and tokens, API requests and errors, account settings, bulk sync route, sync activity and log routes, order sync and points, sync queue (retry schedule, sweep, order and sign-up hand-offs, its REST routes) |
| `tests/js` | Jest (from `@wordpress/scripts`) | Billing and plan tiers, chart ranges and buckets, formats, bulk sync paging and result, event log paging, sync queue helpers, connection badge, JS/PHP constants match |

The sync queue's PHP tests use an in-memory store (`Memory_Sync_Queue_Store` in the bootstrap). The SQL in
`Atria_Connector_Sync_Queue_DB_Store` needs a real database, so it is checked against a local site, not here.

## Setup (once)

```sh
npm install
composer install
```

## Run

```sh
npm test               # everything: JS, then PHP
npm run test:js        # JS only
npm run test:js:watch  # JS, re-running on every save
npm run test:php       # PHP only (same as: composer test)
```

One file or one test:

```sh
npm run test:js -- tests/js/billing.test.js
npm run test:js -- -t "planIndexFor"
vendor/bin/phpunit --filter OrderSyncTest
vendor/bin/phpunit --filter "points_maths"
```

A pass is a tick (✔ / √). A failure is a cross (✘ / ×) with what was expected, what came back, and the
file and line, e.g.:

```
✘ Refresh keeps the settings but not the id or secrets
  Failed asserting that two arrays are identical.
  +    'id' => 'acc-123',
  tests/php/AccountSettingsTest.php:31
```

## How the PHP tests work

`tests/php/bootstrap.php` defines small fakes for the WordPress and WooCommerce functions the plugin
calls. `Fake_WP` holds everything they read and write, and every test starts empty:

- Options and transients: `Fake_WP::$options`, `Fake_WP::$transients`
- HTTP: queue what the API answers with `Fake_WP::respond( 200, array( ... ) )` (or
  `Fake_WP::fail_transport()` for a timeout). Then check `Fake_WP::$requests`, and
  `Fake_WP::request_body( 0 )` for the first request's JSON body.
- Logs: `Fake_WP::logged( 'error' )`
- Orders: `new Fake_Order( 100, array( 'items' => ..., 'meta' => ... ) )`, put in `Fake_WP::$orders`

A test fails if it queues a response the code never used, so the tests also check how many calls are made.

## Adding a test

PHP: add a `test_...` method to a class in `tests/php` that extends `Test_Case`:

```php
public function test_a_500_from_the_logs_api_is_a_502() {
	$this->connect();                                  // store both tokens
	Fake_WP::respond( 500, array( 'message' => 'Down' ) );

	$result = ( new Atria_Connector_Admin() )->get_logs( new WP_REST_Request( array( 'limit' => 20 ) ) );

	$this->assertRestError( 'atria_connector_logs_failed', 502, $result );
}
```

JS: add a `*.test.js` file in `tests/js`, or a `test()` to one there. Code that depends on today's
date uses `jest.useFakeTimers({ now: new Date('2026-11-24T03:00:00Z') })`.

Keep the logic in plain functions (`SyncActivity/utils.js`, `Settings/utils.js`) so it can be
tested without rendering React.

## Not covered

These need a real site and are checked by hand: rendering the full React pages, WooCommerce hooks
firing in order, Action Scheduler running jobs, and the live API itself. `vendor/`, `node_modules/`,
`tests/` and `.phpunit.cache/` are dev-only and should not go in the release zip.
