# Changelog

All notable changes to this package. Versions follow [Semantic Versioning](https://semver.org).

## 1.2.1 — 2026-12-11

### Fixed
- support links point to voikit/connector-php

## 1.2.0 — 2026-12-04

First release on Packagist.

### Added
- `Connector::verifyWebhook()`: checks `X-Voikit-Signature: t=…,v1=…` on Voikit webhooks, with secret rotation.
- `Connector::respond()`: sends what `handleOperation()` returned.
- Constructor options `timeout` and `maxRetryDelay`; `VoikitException::$retryAfter`, `$requestId`, `$details`;
  codes `TIMEOUT`, `BAD_HOST`, `NOT_CONNECTED`.
- `handleOperation(…, $onError)`; constants `STREAMS`, `EVENT_TYPES`, `DELETE_BATCH_MAX`.

### Fixed
- Without `getallheaders()` (PHP 7.2 under FPM and some other setups) the signature headers were not found in `$_SERVER`
  (`HTTP_X_VOIKIT_…`), so every live question was refused as `missing`.
- `Retry-After` was ignored on 429.
- A non-POST request to the live-question endpoint is answered with 405; a reply of the wrong shape from an
  operation is a 500 reported to `$onError`, not passed on.

### Changed
- `Voikit\VoikitException` has its own file (PSR-4); `require 'src/Connector.php'` still brings it along.

## 1.1.0

Internal release: `Voikit\Sync\Worker` (queue, resumable full sync, heartbeat, store events), `PdoStore`,
the Laravel bridge, `events()`, `start()` / `finish()`.
