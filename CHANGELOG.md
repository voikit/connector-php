# Changelog

All notable changes to the Voikit connector SDKs. Versions follow [Semantic Versioning](https://semver.org).
The three packages — [`@voikit/connector`](https://www.npmjs.com/package/@voikit/connector) (Node),
[`voikit/connector`](https://packagist.org/packages/voikit/connector) (PHP) and
[`voikit-connector`](https://pypi.org/project/voikit-connector/) (Python) — share one version line and one protocol (v1).
An entry that concerns one package only starts with its name (**node:**, **php:**, **python:**).

This file is written by the release automation from the commit messages; do not edit it by hand (see [RELEASING.md](./RELEASING.md)).

## 1.2.0 — 2026-12-04

First public release on npm, Packagist and PyPI.

### Node — `@voikit/connector`

**Added**
- `events()`: store events for the account's CRM (order paid, cart abandoned…), 100 a request, each acted on once.
- `start()` / `finish()`: a full sync you drive yourself (one that goes on across cron runs).
- `pair({ kind })`, `Manifest.events`, `SyncSummary.overLimit`, `HeartbeatReply.settings.events`.
- `handleOperation()` (any framework), `createFetchHandler()` (Next.js, Hono, Bun, Deno, Workers),
  `verifyRequestAsync()` and `NonceStore` (Redis or a database as the nonce store).
- `verifyWebhook()`: checks `X-Voikit-Signature: t=…,v1=…` on Voikit webhooks, with secret rotation.
- CommonJS build next to ESM (`require("@voikit/connector")` works on Node 18+).
- `timeoutMs` (default 30 s) and `maxRetryDelayMs`; `VoikitError.requestId`, `.details`, code `TIMEOUT`.

**Fixed**
- A request to a Voikit that never answered could hang forever (no timeout).
- An already-parsed Express body failed with a silent 500; the reason is now reported through `onError`
  (default `console.error`) with what to change.
- `Retry-After: 60` could block a request for a minute; waits are capped by `maxRetryDelayMs`.
- A missing timestamp header was reported as `expired` instead of `missing`.
- `NonceCache` only forgot old nonces after 50,000 entries.

### PHP — `voikit/connector`

**Added**
- `Connector::verifyWebhook()`: checks `X-Voikit-Signature: t=…,v1=…` on Voikit webhooks, with secret rotation.
- `Connector::respond()`: sends what `handleOperation()` returned.
- Constructor options `timeout` and `maxRetryDelay`; `VoikitException::$retryAfter`, `$requestId`, `$details`;
  codes `TIMEOUT`, `BAD_HOST`, `NOT_CONNECTED`.
- `handleOperation(…, $onError)`; constants `STREAMS`, `EVENT_TYPES`, `DELETE_BATCH_MAX`.

**Fixed**
- Without `getallheaders()` (PHP 7.2 under FPM and some other setups) the signature headers were not found in `$_SERVER`
  (`HTTP_X_VOIKIT_…`), so every live question was refused as `missing`.
- `Retry-After` was ignored on 429.
- A non-POST request to the live-question endpoint is answered with 405; a reply of the wrong shape from an
  operation is a 500 reported to `$onError`, not passed on.

**Changed**
- `Voikit\VoikitException` has its own file (PSR-4); `require 'src/Connector.php'` still brings it along.

### Python — `voikit-connector`

**Added**
- `Connector.events()`: store events for the account's CRM, 100 a request, each acted on once.
- `Connector.start()` / `finish()`: a full sync you drive yourself.
- `pair(kind=…)`, `overLimit` in sync summaries, `timeout` and `max_retry_delay`.
- `verify_webhook()`: checks `X-Voikit-Signature: t=…,v1=…` on Voikit webhooks, with secret rotation.
- Type hints and `py.typed`; `Credentials` accepts the camelCase keys of the other SDKs and hides secrets in `repr()`.
- WSGI/Django header names (`HTTP_X_VOIKIT_…`) are read; `datetime` values are sent as ISO-8601.
- `VoikitError.request_id`, `.details`, code `TIMEOUT`; `handle_operation(on_error=…)`.

**Fixed**
- A non-JSON reply (a gateway's HTML error page) raised `ValueError` instead of `VoikitError`.
- A read timeout or a dropped connection was neither retried nor reported as `VoikitError`.
- `handle_operation()` without a nonce store accepted replays; it now uses a process-wide `NonceCache` by default.
- `Retry-After` could block for as long as the server said; waits are capped by `max_retry_delay`.

## Before 1.2.0

Internal releases, never published to a registry:

- **node, python 1.0.0:** pair, sync, heartbeat, live questions.
- **php 1.1.0:** `Voikit\Sync\Worker` (queue, resumable full sync, heartbeat, store events), `PdoStore`, the Laravel bridge, `events()`, `start()` / `finish()`.
